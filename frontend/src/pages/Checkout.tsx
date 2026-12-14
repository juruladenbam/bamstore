import React, { useState, useEffect } from 'react';
import { Box, Container, Heading, Text, VStack, Input, NativeSelect, Button, RadioGroup, Stack, Separator, HStack } from '@chakra-ui/react';
import { useCart } from '../context/CartContext';
import client from '../api/client';
import { useNavigate } from 'react-router-dom';
import { toaster } from '../components/ui/toaster';
import {
  DialogRoot,
  DialogContent,
  DialogHeader,
  DialogTitle,
  DialogBody,
  DialogFooter,
  DialogActionTrigger,
} from '../components/ui/dialog';

import { QOBILAHS } from '../constants';

const Checkout: React.FC = () => {
  const { items, total, clearCart, removeFromCart } = useCart();
  const navigate = useNavigate();

  const [formData, setFormData] = useState({
    checkout_name: '',
    phone_number: '',
    qobilah: QOBILAHS[0],
    payment_method: 'transfer'
  });
  const [errors, setErrors] = useState<Record<string, boolean>>({});
  const [loading, setLoading] = useState(false);
  const [isDialogOpen, setIsDialogOpen] = useState(false);
  const [paymentMethods, setPaymentMethods] = useState<any[]>([]);
  const [cashDescription, setCashDescription] = useState('Silakan bayar di Sekretariat.');
  const [couponCode, setCouponCode] = useState('');
  const [appliedCoupon, setAppliedCoupon] = useState<{
    code: string;
    discount_amount: number;
    final_total: number;
  } | null>(null);
  const [isCheckingCoupon, setIsCheckingCoupon] = useState(false);

  useEffect(() => {
    client.get('/settings')
      .then(res => {
        if (res.data.payment_methods) {
          setPaymentMethods(res.data.payment_methods);
        }
        if (res.data.cash_payment_description) {
          setCashDescription(res.data.cash_payment_description);
        }
      })
      .catch(err => console.error(err));
  }, []);

  // Reset coupon if total changes
  useEffect(() => {
    if (appliedCoupon) {
      removeCoupon();
      toaster.create({
        title: "Kupon dilepas",
        description: "Keranjang belanja berubah, silakan masukkan kembali kode kupon jika masih ingin digunakan.",
        type: "info",
      });
    }
  }, [total]);

  // Auto-complete state
  const [searchResults, setSearchResults] = useState<any[]>([]);
  const [showSuggestions, setShowSuggestions] = useState<{ field: 'name' | 'phone' | null }>({ field: null });
  const searchTimeout = React.useRef<any>(null);

  const handleSearch = (value: string, field: 'name' | 'phone') => {
    if (searchTimeout.current) clearTimeout(searchTimeout.current);

    if (value.length > 2) {
      searchTimeout.current = setTimeout(() => {
        client.get(`/members/search?query=${value}`)
          .then(res => {
            if (res.data && res.data.length > 0) {
              setSearchResults(res.data);
              setShowSuggestions({ field });
            } else {
              setShowSuggestions({ field: null });
            }
          })
          .catch(err => console.error(err));
      }, 300);
    } else {
      setShowSuggestions({ field: null });
    }
  };

  const handlePhoneChange = (e: React.ChangeEvent<HTMLInputElement>) => {
    const value = e.target.value;
    setFormData(prev => ({ ...prev, phone_number: value }));
    if (errors.phone_number) setErrors(prev => ({ ...prev, phone_number: false }));
    handleSearch(value, 'phone');
  };

  const handleNameChange = (e: React.ChangeEvent<HTMLInputElement>) => {
    const value = e.target.value;
    setFormData(prev => ({ ...prev, checkout_name: value }));
    if (errors.checkout_name) setErrors(prev => ({ ...prev, checkout_name: false }));
    handleSearch(value, 'name');
  };

  const selectMember = (member: any) => {
    setFormData(prev => ({
      ...prev,
      checkout_name: member.name,
      phone_number: member.phone_number || '',
      qobilah: member.qobilah || QOBILAHS[0]
    }));
    setShowSuggestions({ field: null });
  };

  const handlePlaceOrderClick = () => {
    const newErrors: Record<string, boolean> = {};
    const errorMessages: string[] = [];

    if (!formData.checkout_name.trim()) {
      newErrors.checkout_name = true;
      errorMessages.push("Nama harus diisi");
    }
    if (!formData.phone_number.trim()) {
      newErrors.phone_number = true;
      errorMessages.push("Nomor Telepon harus diisi");
    }

    if (Object.keys(newErrors).length > 0) {
      setErrors(newErrors);
      toaster.create({
        title: "Kesalahan Validasi",
        description: errorMessages.join("\n"),
        type: "error",
      });
      return;
    }

    setIsDialogOpen(true);
  };

  const checkCoupon = async () => {
    if (!couponCode.trim()) return;

    setIsCheckingCoupon(true);
    try {
      const res = await client.post('/coupons/check', {
        code: couponCode,
        cart_total: total,
        phone_number: formData.phone_number
      });

      if (res.data.valid) {
        setAppliedCoupon({
          code: res.data.code,
          discount_amount: res.data.discount_amount,
          final_total: res.data.final_total
        });
        toaster.create({
          title: "Berhasil",
          description: `Kupon ${res.data.code} terpasang!`,
          type: "success",
        });
      }
    } catch (error: any) {
      setAppliedCoupon(null);
      toaster.create({
        title: "Gagal pasang kupon",
        description: error.response?.data?.message || "Terjadi kesalahan",
        type: "error",
      });
    } finally {
      setIsCheckingCoupon(false);
    }
  };

  const removeCoupon = () => {
    setAppliedCoupon(null);
    setCouponCode('');
  };

  const handleConfirmOrder = async () => {
    setLoading(true);
    try {
      const payload = {
        ...formData,
        items: items.map(item => ({
          product_id: item.product.id,
          sku_id: item.sku_id,
          variant_ids: item.variants.map(v => v.id),
          quantity: item.quantity,
          recipient_name: item.recipient_name === 'Myself' ? formData.checkout_name : item.recipient_name,
          recipient_phone: (item.recipient_name === 'Myself' || item.recipient_name === formData.checkout_name) ? formData.phone_number : (item.recipient_phone || null),
          recipient_qobilah: (item.recipient_name === 'Myself' || item.recipient_name === formData.checkout_name) ? formData.qobilah : (item.recipient_qobilah || null),
        })),
        coupon_code: appliedCoupon ? appliedCoupon.code : null
      };

      const res = await client.post('/checkout', payload);
      clearCart();
      setIsDialogOpen(false);
      toaster.create({
        title: "Pesanan Berhasil",
        description: "Pesanan Anda telah berhasil dibuat!",
        type: "success",
      });
      navigate(`/order-confirmation/${res.data.order_number}`, {
        state: {
          orderId: res.data.order_id,
          orderNumber: res.data.order_number,
          totalAmount: res.data.total_amount,
          discountAmount: res.data.discount_amount,
          grandTotal: res.data.grand_total,
          couponCode: appliedCoupon ? appliedCoupon.code : null,
          items: items,
          formData: formData,
          settings: {
            payment_methods: paymentMethods,
            cash_payment_description: cashDescription
          }
        }
      });
    } catch (error) {
      console.error(error);
      const err = error as { response?: { data?: { message?: string } } };
      toaster.create({
        title: "Pesanan Gagal",
        description: err.response?.data?.message || "Gagal membuat pesanan. Silakan coba lagi.",
        type: "error",
      });
      setIsDialogOpen(false);
    } finally {
      setLoading(false);
    }
  };

  if (items.length === 0) {
    return <Container py={10}><Text>Keranjang Anda kosong.</Text></Container>;
  }

  return (
    <Container maxW="container.md" py={10}>
      <Heading mb={6}>Pembayaran</Heading>

      <VStack gap={6} align="stretch">
        <Box borderWidth="1px" borderRadius="lg" p={4}>
          <Heading size="md" mb={4}>Item Keranjang</Heading>
          {items.map((item, index) => {
            const unitPrice = item.unit_price;

            return (
              <Box key={index} mb={4} p={2} bg="gray.50" borderRadius="md">
                <Text fontWeight="bold">{item.product.name}</Text>
                {item.variants.length > 0 && (
                  <Text fontSize="sm" color="gray.600">
                    Varian: {item.variants.map(v => v.name).join(', ')}
                  </Text>
                )}
                <Text fontSize="sm">Untuk: {item.recipient_name}</Text>
                <Text fontSize="sm">Jml: {item.quantity} x Rp {unitPrice.toLocaleString()}</Text>
                <Button size="xs" colorPalette="red" variant="ghost" onClick={() => removeFromCart(index)}>Hapus</Button>
              </Box>
            );
          })}
          <Separator my={4} />
          {appliedCoupon && (
            <VStack align="stretch" gap={1} mb={2}>
              <Stack direction="row" justify="space-between">
                <Text>Subtotal</Text>
                <Text>Rp {total.toLocaleString()}</Text>
              </Stack>
              <Stack direction="row" justify="space-between" color="green.600">
                <Box>
                  <Text as="span">Diskon ({appliedCoupon.code})</Text>
                  <Button size="xs" variant="ghost" colorPalette="red" ml={2} h="auto" p={0} onClick={removeCoupon}>Hapus</Button>
                </Box>
                <Text>-Rp {appliedCoupon.discount_amount.toLocaleString()}</Text>
              </Stack>
            </VStack>
          )}
          <Text fontSize="xl" fontWeight="bold" textAlign="right">
            Total Bayar: Rp {(appliedCoupon ? appliedCoupon.final_total : total).toLocaleString()}
          </Text>
        </Box>

        <Box borderWidth="1px" borderRadius="lg" p={4}>
          <Heading size="md" mb={4}>Kupon Diskon</Heading>
          <Stack direction="row">
            <Input
              placeholder="Masukkan kode kupon"
              value={couponCode}
              onChange={(e) => setCouponCode(e.target.value.toUpperCase())}
              disabled={!!appliedCoupon}
            />
            <Button
              colorPalette="teal"
              onClick={checkCoupon}
              loading={isCheckingCoupon}
              disabled={!!appliedCoupon || !couponCode.trim()}
            >
              Apply
            </Button>
          </Stack>
        </Box>

        <Box borderWidth="1px" borderRadius="lg" p={4}>
          <Heading size="md" mb={4}>Detail Anda</Heading>
          <VStack gap={4}>
            <Box w="full" position="relative">
              <HStack justify="space-between" mb={1}>
                <Text>Nama <Text as="span" color="red.500">*</Text></Text>
                {items.length > 0 && (
                  <Button
                    size="xs"
                    variant="ghost"
                    colorPalette="blue"
                    onClick={() => {
                      const firstRecipient = items[0].recipient_name;
                      if (firstRecipient && firstRecipient !== 'Myself') {
                        setFormData(prev => ({ ...prev, checkout_name: firstRecipient }));
                      }
                    }}
                  >
                    Sama dengan Penerima
                  </Button>
                )}
              </HStack>
              <Input
                value={formData.checkout_name}
                onChange={handleNameChange}
                onBlur={() => setTimeout(() => setShowSuggestions({ field: null }), 200)}
                placeholder="Nama Anda"
                borderColor={errors.checkout_name ? "red.500" : undefined}
                autoComplete="off"
              />
              {showSuggestions.field === 'name' && searchResults.length > 0 && (
                <Box
                  position="absolute"
                  top="100%"
                  left={0}
                  right={0}
                  zIndex={10}
                  bg="white"
                  borderWidth="1px"
                  borderRadius="md"
                  boxShadow="md"
                  maxH="200px"
                  overflowY="auto"
                >
                  {searchResults.map((member, idx) => (
                    <Box
                      key={idx}
                      p={2}
                      _hover={{ bg: "gray.100", cursor: "pointer" }}
                      onClick={() => selectMember(member)}
                    >
                      <Text fontWeight="bold" fontSize="sm">{member.name}</Text>
                      <Text fontSize="xs" color="gray.600">
                        {member.phone_number ? `${member.phone_number} - ` : ''}{member.qobilah || ''}
                      </Text>
                    </Box>
                  ))}
                </Box>
              )}
            </Box>
            <Box w="full" position="relative">
              <Text mb={1}>Nomor Telepon <Text as="span" color="red.500">*</Text></Text>
              <Input
                value={formData.phone_number}
                onChange={handlePhoneChange}
                onBlur={() => setTimeout(() => setShowSuggestions({ field: null }), 200)}
                placeholder="08..."
                borderColor={errors.phone_number ? "red.500" : undefined}
                autoComplete="off"
              />
              {showSuggestions.field === 'phone' && searchResults.length > 0 && (
                <Box
                  position="absolute"
                  top="100%"
                  left={0}
                  right={0}
                  zIndex={10}
                  bg="white"
                  borderWidth="1px"
                  borderRadius="md"
                  boxShadow="md"
                  maxH="200px"
                  overflowY="auto"
                >
                  {searchResults.map((member, idx) => (
                    <Box
                      key={idx}
                      p={2}
                      _hover={{ bg: "gray.100", cursor: "pointer" }}
                      onClick={() => selectMember(member)}
                    >
                      <Text fontWeight="bold" fontSize="sm">{member.phone_number || 'Tidak ada nomor'}</Text>
                      <Text fontSize="xs" color="gray.600">
                        {member.name} - {member.qobilah || ''}
                      </Text>
                    </Box>
                  ))}
                </Box>
              )}
            </Box>
            <Box w="full">
              <Text mb={1}>Qobilah</Text>
              <NativeSelect.Root>
                <NativeSelect.Field
                  value={formData.qobilah}
                  onChange={e => setFormData({ ...formData, qobilah: e.target.value })}
                >
                  {QOBILAHS.map(q => <option key={q} value={q}>{q}</option>)}
                </NativeSelect.Field>
              </NativeSelect.Root>
            </Box>
          </VStack>
        </Box>

        <Box borderWidth="1px" borderRadius="lg" p={4}>
          <Heading size="md" mb={4}>Metode Pembayaran</Heading>
          <RadioGroup.Root
            value={formData.payment_method}
            onValueChange={e => setFormData({ ...formData, payment_method: e.value || 'transfer' })}
          >
            <Stack direction="row" gap={4}>
              <RadioGroup.Item value="transfer">
                <RadioGroup.ItemHiddenInput />
                <RadioGroup.ItemControl />
                <RadioGroup.ItemText>Transfer Bank</RadioGroup.ItemText>
              </RadioGroup.Item>
              <RadioGroup.Item value="cash">
                <RadioGroup.ItemHiddenInput />
                <RadioGroup.ItemControl />
                <RadioGroup.ItemText>Tunai</RadioGroup.ItemText>
              </RadioGroup.Item>
            </Stack>
          </RadioGroup.Root>

          <Box mt={4} p={3} bg="blue.50" borderRadius="md">
            {formData.payment_method === 'transfer' ? (
              <VStack align="start" gap={2}>
                <Text fontWeight="medium">Silakan transfer ke salah satu rekening berikut:</Text>
                {paymentMethods.length > 0 ? (
                  paymentMethods.map((method, idx) => (
                    <Box key={idx}>
                      <Text fontWeight="bold">{method.bankName} - {method.accountNumber}</Text>
                      <Text fontSize="sm">a.n {method.accountHolder}</Text>
                      {method.description && <Text fontSize="xs" color="gray.600">{method.description}</Text>}
                    </Box>
                  ))
                ) : (
                  <Text>Belum ada rekening bank yang dikonfigurasi.</Text>
                )}
              </VStack>
            ) : (
              <Text>{cashDescription}</Text>
            )}
          </Box>
        </Box>

        <Button colorPalette="teal" size="lg" onClick={handlePlaceOrderClick} loading={loading}>
          Pesan Sekarang
        </Button>

        <DialogRoot open={isDialogOpen} onOpenChange={(e) => setIsDialogOpen(e.open)}>
          <DialogContent>
            <DialogHeader>
              <DialogTitle>Konfirmasi Pesanan</DialogTitle>
            </DialogHeader>
            <DialogBody>
              <VStack align="stretch" gap={4}>
                <Text>Silakan periksa detail pesanan Anda:</Text>

                <Box bg="gray.50" p={3} borderRadius="md">
                  <Text fontWeight="bold" mb={2}>Item ({items.length})</Text>
                  <VStack align="stretch" gap={2} mb={3}>
                    {items.map((item, index) => {
                      const unitPrice = item.unit_price;
                      const itemTotal = unitPrice * item.quantity;

                      return (
                        <Box key={index} p={2} bg="white" borderRadius="sm" borderWidth="1px">
                          <Text fontWeight="semibold" fontSize="sm">{item.product.name}</Text>
                          {item.variants.length > 0 && (
                            <Text fontSize="xs" color="gray.600">
                              {item.variants.map(v => v.name).join(', ')}
                            </Text>
                          )}
                          <Text fontSize="xs" color="gray.600">Untuk: {item.recipient_name}</Text>
                          <Stack direction="row" justify="space-between" mt={1}>
                            <Text fontSize="xs">{item.quantity} x Rp {unitPrice.toLocaleString()}</Text>
                            <Text fontSize="xs" fontWeight="bold">Rp {itemTotal.toLocaleString()}</Text>
                          </Stack>
                        </Box>
                      );
                    })}
                  </VStack>
                  <Separator mb={2} borderColor="gray.300" />
                  <Stack direction="row" justify="space-between">
                    <Text>Subtotal</Text>
                    <Text>Rp {total.toLocaleString()}</Text>
                  </Stack>
                  {appliedCoupon && (
                    <Stack direction="row" justify="space-between" color="green.600" fontSize="sm">
                      <Text>Diskon ({appliedCoupon.code})</Text>
                      <Text>-Rp {appliedCoupon.discount_amount.toLocaleString()}</Text>
                    </Stack>
                  )}
                  <Stack direction="row" justify="space-between" pt={1}>
                    <Text fontWeight="bold">Total Pembayaran</Text>
                    <Text fontWeight="bold" color="teal.600">
                      Rp {(appliedCoupon ? appliedCoupon.final_total : total).toLocaleString()}
                    </Text>
                  </Stack>
                </Box>

                <Box bg="gray.50" p={3} borderRadius="md">
                  <Text fontWeight="bold">Penerima</Text>
                  <Text fontSize="sm">{formData.checkout_name}</Text>
                  <Text fontSize="sm">{formData.phone_number}</Text>
                  <Text fontSize="sm">{formData.qobilah}</Text>
                </Box>
                <Box bg="gray.50" p={3} borderRadius="md">
                  <Text fontWeight="bold">Metode Pembayaran</Text>
                  <Text fontSize="sm" textTransform="capitalize">{formData.payment_method === 'transfer' ? 'Transfer Bank' : 'Tunai'}</Text>
                </Box>
                <Text fontSize="sm" color="gray.600">
                  Apakah semua detail sudah benar?
                </Text>
              </VStack>
            </DialogBody>
            <DialogFooter>
              <DialogActionTrigger asChild>
                <Button variant="outline">Batal</Button>
              </DialogActionTrigger>
              <Button colorPalette="teal" onClick={handleConfirmOrder} loading={loading}>
                Konfirmasi Pesanan
              </Button>
            </DialogFooter>
          </DialogContent>
        </DialogRoot>
      </VStack>
    </Container>
  );
};

export default Checkout;
