import React, { useEffect, useState } from 'react';
import { Link as RouterLink } from 'react-router-dom';
import {
  Badge,
  Box,
  Button,
  Card,
  Checkbox,
  HStack,
  Heading,
  Input,
  NativeSelect,
  Stack,
  Text,
  Textarea,
  Link as ChakraLink,
} from '@chakra-ui/react';
import { FiRefreshCw, FiPlay, FiEdit3, FiCheck, FiX, FiCopy, FiDownload, FiRotateCcw, FiTrash2 } from 'react-icons/fi';
import client from '../../api/client';
import { QOBILAHS } from '../../constants';
import { toaster } from '../../components/ui/toaster';
import {
  DialogRoot,
  DialogContent,
  DialogHeader,
  DialogTitle,
  DialogBody,
  DialogFooter,
  DialogActionTrigger,
} from '../../components/ui/dialog';

const STATUS_COLORS: Record<string, string> = {
  needs_review: 'orange',
  draft: 'blue',
  approved: 'green',
  rejected: 'red',
  duplicate: 'purple',
  imported: 'teal',
  superseded: 'gray',
};

const todayString = () => {
  const d = new Date();
  const offset = d.getTimezoneOffset();
  return new Date(d.getTime() - offset * 60000).toISOString().split('T')[0];
};

const AdminChatOrders: React.FC<{
  embedded?: boolean;
  focusCandidateId?: number | null;
  onFocusHandled?: () => void;
}> = ({ embedded = false, focusCandidateId = null, onFocusHandled }) => {
  const [candidates, setCandidates] = useState<any[]>([]);
  const [statuses, setStatuses] = useState<Record<string, string>>({});
  const [products, setProducts] = useState<any[]>([]);
  const [loading, setLoading] = useState(true);
  const [summarizing, setSummarizing] = useState(false);
  const [summaryDate, setSummaryDate] = useState(todayString());
  const [filterStatus, setFilterStatus] = useState('');
  const [dateFrom, setDateFrom] = useState('');
  const [dateTo, setDateTo] = useState('');
  const [duplicatesOnly, setDuplicatesOnly] = useState(false);
  const [selected, setSelected] = useState<any | null>(null);
  const [saving, setSaving] = useState(false);
  const [selectedItemIds, setSelectedItemIds] = useState<number[]>([]);
  const [moveTargetId, setMoveTargetId] = useState('');
  const [moving, setMoving] = useState(false);
  const [memberResults, setMemberResults] = useState<any[]>([]);
  const [suggestionField, setSuggestionField] = useState<'name' | 'phone' | null>(null);
  const searchTimer = React.useRef<any>(null);

  const fetchCandidates = async () => {
    setLoading(true);
    try {
      const params: Record<string, any> = {};
      if (filterStatus) params.status = filterStatus;
      if (dateFrom) params.date_from = dateFrom;
      if (dateTo) params.date_to = dateTo;
      if (duplicatesOnly) params.duplicates_only = 1;
      const res = await client.get('/admin/wa-order-candidates', { params });
      setCandidates(Array.isArray(res.data?.candidates) ? res.data.candidates : []);
      setStatuses(res.data?.statuses || {});
    } catch (error: any) {
      console.error(error);
      toaster.create({
        title: 'Gagal mengambil kandidat pesanan',
        description: error?.response?.data?.message,
        type: 'error',
      });
    } finally {
      setLoading(false);
    }
  };

  const fetchProducts = async () => {
    try {
      const res = await client.get('/admin/products');
      setProducts(Array.isArray(res.data) ? res.data : []);
    } catch (error) {
      console.error(error);
    }
  };

  useEffect(() => {
    fetchProducts();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  useEffect(() => {
    fetchCandidates();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [filterStatus, dateFrom, dateTo, duplicatesOnly]);

  const handleSummarize = async () => {
    setSummarizing(true);
    try {
      const res = await client.post('/admin/wablas/summarize', {
        date: summaryDate,
        force: true,
      });
      if (res.data?.success) {
        toaster.create({ title: 'Ringkasan selesai diproses', type: 'success' });
      } else {
        const err = (res.data?.runs || []).map((r: any) => r.error).filter(Boolean).join('; ');
        toaster.create({
          title: 'Ringkasan gagal sebagian',
          description: err || res.data?.message,
          type: 'warning',
        });
      }
      fetchCandidates();
    } catch (error: any) {
      toaster.create({
        title: 'Gagal memproses ringkasan',
        description: error?.response?.data?.message || 'Terjadi kesalahan',
        type: 'error',
      });
    } finally {
      setSummarizing(false);
    }
  };

  const runAction = async (candidate: any, action: string, body: any = {}) => {
    try {
      const res = await client.post(`/admin/wa-order-candidates/${candidate.id}/${action}`, body);
      toaster.create({ title: res.data?.message || 'Berhasil', type: 'success' });
      fetchCandidates();
      if (selected && selected.id === candidate.id) {
        setSelected(null);
      }
    } catch (error: any) {
      const data = error?.response?.data;
      if (action === 'import' && data?.requires_confirmation && !body?.force) {
        if (window.confirm(`${data.message}\n\nTetap lanjutkan import?`)) {
          return runAction(candidate, action, { ...body, force: true });
        }
        return;
      }
      toaster.create({
        title: 'Gagal',
        description: data?.message || 'Terjadi kesalahan',
        type: 'error',
      });
    }
  };

  const openEdit = (candidate: any) => {
    setSelected(JSON.parse(JSON.stringify(candidate)));
    setSelectedItemIds([]);
    setMoveTargetId('');
    setSuggestionField(null);
    setMemberResults([]);
  };

  const searchMembers = (value: string, field: 'name' | 'phone') => {
    if (searchTimer.current) clearTimeout(searchTimer.current);
    if (value.trim().length > 2) {
      searchTimer.current = setTimeout(() => {
        client
          .get(`/members/search?query=${encodeURIComponent(value.trim())}`)
          .then((res) => {
            const results = Array.isArray(res.data) ? res.data : [];
            setMemberResults(results);
            setSuggestionField(results.length > 0 ? field : null);
          })
          .catch((err) => console.error(err));
      }, 300);
    } else {
      setSuggestionField(null);
    }
  };

  const handleCandidateNameChange = (value: string) => {
    updateSelected('checkout_name', value);
    searchMembers(value, 'name');
  };

  const handleCandidatePhoneChange = (value: string) => {
    updateSelected('phone_number', value);
    searchMembers(value, 'phone');
  };

  const selectMemberSuggestion = (member: any) => {
    setSelected((prev: any) =>
      prev
        ? {
            ...prev,
            checkout_name: member.name || '',
            phone_number: member.phone_number || '',
            qobilah: member.qobilah || QOBILAHS[0],
          }
        : prev
    );
    setSuggestionField(null);
  };

  const updateItemProduct = (index: number, productId: number | null) => {
    setSelected((prev: any) => {
      if (!prev) return prev;
      const items = [...prev.items];
      items[index] = { ...items[index], product_id: productId, variant_ids: [], sku: null };
      return { ...prev, items };
    });
  };

  const toggleVariantForItem = (index: number, variant: any) => {
    setSelected((prev: any) => {
      if (!prev) return prev;
      const items = [...prev.items];
      const item = items[index];
      const product = products.find((p: any) => p.id === item.product_id);
      const type = variant.type || 'General';
      const sameTypeIds = new Set(
        (product?.variants || [])
          .filter((v: any) => (v.type || 'General') === type)
          .map((v: any) => v.id)
      );
      const current: number[] = item.variant_ids || [];
      const remaining = current.filter((id) => !sameTypeIds.has(id));
      const wasSelected = current.includes(variant.id);
      items[index] = {
        ...item,
        variant_ids: wasSelected ? remaining : [...remaining, variant.id],
      };
      return { ...prev, items };
    });
  };

  const validateVariantSelection = (candidate: any): string | null => {
    const items = candidate.items || [];
    for (let i = 0; i < items.length; i++) {
      const item = items[i];
      if (!item.product_id) continue;
      const product = products.find((p: any) => p.id === item.product_id);
      if (!product) continue;
      const variants = product.variants || [];
      const selectedIds: number[] = (item.variant_ids || []).map(Number);

      if (variants.length === 0) {
        if (selectedIds.length > 0) {
          return `Item #${i + 1}: produk ini tidak memiliki varian.`;
        }
        continue;
      }

      const validIds = variants.map((v: any) => v.id);
      if (selectedIds.some((id) => !validIds.includes(id))) {
        return `Item #${i + 1}: pilihan varian tidak valid untuk produk ini.`;
      }

      const types = Array.from(new Set(variants.map((v: any) => v.type || 'General')));
      for (const type of types) {
        const idsOfType = variants
          .filter((v: any) => (v.type || 'General') === type)
          .map((v: any) => v.id);
        const selectedOfType = selectedIds.filter((id) => idsOfType.includes(id));
        if (selectedOfType.length === 0) {
          return `Item #${i + 1}: silakan pilih varian ${type}.`;
        }
        if (selectedOfType.length > 1) {
          return `Item #${i + 1}: hanya boleh memilih satu varian untuk ${type}.`;
        }
      }

      const sortedSelected = [...selectedIds].sort((a, b) => a - b);
      const matchingSku = (product.skus || []).find((s: any) => {
        const ids = [...(s.variant_ids || [])].map(Number).sort((a: number, b: number) => a - b);
        return (
          ids.length === sortedSelected.length &&
          ids.every((val: number, idx: number) => val === sortedSelected[idx])
        );
      });
      if (!matchingSku) {
        return `Item #${i + 1}: kombinasi varian yang dipilih tidak tersedia.`;
      }
    }
    return null;
  };

  useEffect(() => {
    if (!focusCandidateId || candidates.length === 0) return;
    const match = candidates.find((c: any) => c.id === focusCandidateId);
    if (match) {
      openEdit(match);
      onFocusHandled?.();
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [focusCandidateId, candidates]);

  const updateSelected = (key: string, value: any) => {
    setSelected((prev: any) => (prev ? { ...prev, [key]: value } : prev));
  };

  const updateSelectedItem = (index: number, key: string, value: any) => {
    setSelected((prev: any) => {
      if (!prev) return prev;
      const items = [...prev.items];
      items[index] = { ...items[index], [key]: value };
      return { ...prev, items };
    });
  };


  const handleSaveSelected = async () => {
    if (!selected) return;
    const variantError = validateVariantSelection(selected);
    if (variantError) {
      toaster.create({
        title: 'Validasi varian gagal',
        description: variantError,
        type: 'error',
      });
      return;
    }
    setSaving(true);
    try {
      const payload = {
        checkout_name: selected.checkout_name || null,
        phone_number: selected.phone_number || null,
        qobilah: selected.qobilah || null,
        payment_method: selected.payment_method || null,
        notes: selected.notes || null,
        format_source: selected.format_source || null,
        items: (selected.items || []).map((item: any) => ({
          id: item.id,
          product_id: item.product_id || null,
          recipient_name: item.recipient_name || null,
          quantity: Number(item.quantity) || 1,
          variant_ids: item.variant_ids || [],
          matched_name: item.matched_name || null,
        })),
      };
      const res = await client.put(`/admin/wa-order-candidates/${selected.id}`, payload);
      toaster.create({ title: 'Perubahan kandidat disimpan', type: 'success' });
      if (res.data?.candidate) {
        setSelected(JSON.parse(JSON.stringify(res.data.candidate)));
      }
      fetchCandidates();
    } catch (error: any) {
      toaster.create({
        title: 'Gagal menyimpan',
        description: error?.response?.data?.message || 'Terjadi kesalahan',
        type: 'error',
      });
    } finally {
      setSaving(false);
    }
  };

  const handleDeleteCandidate = async (candidate: any) => {
    if (!window.confirm('Hapus kandidat pesanan ini beserta item-itemnya?')) return;
    try {
      const res = await client.delete(`/admin/wa-order-candidates/${candidate.id}`);
      toaster.create({ title: res.data?.message || 'Kandidat dihapus', type: 'success' });
      if (selected && selected.id === candidate.id) {
        setSelected(null);
      }
      fetchCandidates();
    } catch (error: any) {
      toaster.create({
        title: 'Gagal menghapus kandidat',
        description: error?.response?.data?.message || 'Terjadi kesalahan',
        type: 'error',
      });
    }
  };

  const confirmAction = (candidate: any, action: string, question: string) => {
    if (!window.confirm(question)) return;
    runAction(candidate, action);
  };

  const handleReject = (candidate: any) => {
    const reason = window.prompt('Alasan penolakan (opsional):', '');
    if (reason === null) return;
    runAction(candidate, 'reject', { reason });
  };

  const toggleItemSelection = (id: number, checked: boolean) => {
    setSelectedItemIds((prev) => (checked ? [...new Set([...prev, id])] : prev.filter((x) => x !== id)));
  };

  const handleMoveItems = async () => {
    if (!selected || selectedItemIds.length === 0) return;
    setMoving(true);
    try {
      const res = await client.post(`/admin/wa-order-candidates/${selected.id}/move-items`, {
        item_ids: selectedItemIds,
        target_candidate_id: moveTargetId ? Number(moveTargetId) : null,
      });
      toaster.create({ title: res.data?.message || 'Item berhasil dipindahkan', type: 'success' });
      setSelected(null);
      setSelectedItemIds([]);
      setMoveTargetId('');
      fetchCandidates();
    } catch (error: any) {
      toaster.create({
        title: 'Gagal memindahkan item',
        description: error?.response?.data?.message || 'Terjadi kesalahan',
        type: 'error',
      });
    } finally {
      setMoving(false);
    }
  };

  const renderStatus = (status: string) => (
    <Badge colorPalette={STATUS_COLORS[status] || 'gray'}>{statuses[status] || status}</Badge>
  );

  return (
    <Box>
      <HStack justify="space-between" align="flex-start" mb={6} wrap="wrap" gap={4}>
        {!embedded && (
          <Box>
            <Heading>Pesanan dari Chat</Heading>
            <Text color="gray.500" fontSize="sm">
              Hasil ringkasan chat grup yang perlu direview sebelum diimport menjadi pesanan.
            </Text>
          </Box>
        )}
        <HStack gap={2} ml={embedded ? 'auto' : undefined}>
          <Input
            type="date"
            size="sm"
            value={summaryDate}
            onChange={(e) => setSummaryDate(e.target.value)}
            maxW="170px"
          />
          <Button colorPalette="blue" onClick={handleSummarize} loading={summarizing}>
            <FiPlay /> Ringkas Sekarang
          </Button>
        </HStack>
      </HStack>

      <HStack gap={3} mb={4} wrap="wrap" align="flex-end">
        <Box>
          <Text fontSize="xs" mb={1} fontWeight="medium">Status</Text>
          <NativeSelect.Root size="sm">
            <NativeSelect.Field value={filterStatus} onChange={(e) => setFilterStatus(e.target.value)}>
              <option value="">Semua Status</option>
              {Object.entries(statuses).map(([value, label]) => (
                <option key={value} value={value}>{label}</option>
              ))}
            </NativeSelect.Field>
          </NativeSelect.Root>
        </Box>
        <Box>
          <Text fontSize="xs" mb={1} fontWeight="medium">Dari Tanggal</Text>
          <Input type="date" size="sm" value={dateFrom} onChange={(e) => setDateFrom(e.target.value)} />
        </Box>
        <Box>
          <Text fontSize="xs" mb={1} fontWeight="medium">Sampai Tanggal</Text>
          <Input type="date" size="sm" value={dateTo} onChange={(e) => setDateTo(e.target.value)} />
        </Box>
        <Checkbox.Root
          checked={duplicatesOnly}
          onCheckedChange={(e) => setDuplicatesOnly(!!e.checked)}
        >
          <Checkbox.HiddenInput />
          <Checkbox.Control><Checkbox.Indicator /></Checkbox.Control>
          <Checkbox.Label>Hanya kemungkinan duplikat</Checkbox.Label>
        </Checkbox.Root>
        <Button size="sm" variant="outline" onClick={fetchCandidates}>
          <FiRefreshCw /> Refresh
        </Button>
      </HStack>

      {loading ? (
        <Text color="gray.500">Memuat...</Text>
      ) : candidates.length === 0 ? (
        <Card.Root>
          <Card.Body>
            <Text color="gray.500">
              Belum ada kandidat pesanan. Klik "Ringkas Sekarang" untuk memproses chat pada tanggal tertentu.
            </Text>
          </Card.Body>
        </Card.Root>
      ) : (
        <Stack gap={4}>
          {candidates.map((candidate) => (
            <Card.Root key={candidate.id}>
              <Card.Body>
                <Stack gap={2}>
                  <HStack justify="space-between" align="flex-start" wrap="wrap" gap={2}>
                    <HStack gap={2} wrap="wrap">
                      <Heading size="sm">
                        {candidate.checkout_name || '(Tanpa nama)'}
                      </Heading>
                      {renderStatus(candidate.status)}
                      {candidate.duplicate_flag && candidate.duplicate_of_order_id ? (
                        <Badge colorPalette="red">
                          Sudah ada di pesanan{candidate.matched_order_number ? ` ${candidate.matched_order_number}` : ''}
                        </Badge>
                      ) : candidate.duplicate_flag ? (
                        <Badge colorPalette="red">Kemungkinan duplikat</Badge>
                      ) : candidate.status !== 'imported' && candidate.status !== 'superseded' ? (
                        <Badge colorPalette="gray" variant="subtle">Belum diinput</Badge>
                      ) : null}
                      {candidate.format_source && (
                        <Badge colorPalette="gray">{candidate.format_source}</Badge>
                      )}
                    </HStack>
                    <Text fontSize="xs" color="gray.500">
                      #{candidate.id} • {candidate.candidate_date || '-'} • {candidate.group_name || candidate.group_id || '-'}
                      {candidate.confidence !== null && candidate.confidence !== undefined
                        ? ` • confidence ${Number(candidate.confidence).toFixed(2)}`
                        : ''}
                    </Text>
                  </HStack>

                  <HStack gap={4} wrap="wrap" fontSize="sm">
                    <Text><b>HP:</b> {candidate.phone_number || '-'}</Text>
                    <Text><b>Qobilah:</b> {candidate.qobilah || '-'}</Text>
                    <Text><b>Pembayaran:</b> {candidate.payment_method || '-'}</Text>
                  </HStack>

                  <Box pl={2} borderLeftWidth="2px" borderColor="gray.200">
                    {(candidate.items || []).map((item: any) => (
                      <Text key={item.id} fontSize="sm">
                        {item.quantity}x {item.product?.name || item.matched_name || '(produk belum dipilih)'}
                        {item.sku ? ` [${item.sku}]` : ''}
                        {' → '}{item.recipient_name || '-'}
                        {item.resolution_status === 'needs_review' && (
                          <Badge ml={2} colorPalette="orange" size="xs">Perlu dicek</Badge>
                        )}
                      </Text>
                    ))}
                    {(candidate.items || []).length === 0 && (
                      <Text fontSize="sm" color="red.500">Tidak ada item terdeteksi.</Text>
                    )}
                  </Box>

                  {candidate.duplicate_flag && candidate.duplicate_reason && (
                    <Text fontSize="sm" color="red.600">{candidate.duplicate_reason}</Text>
                  )}
                  {candidate.ai_notes && (
                    <Text fontSize="sm" color="orange.700">Catatan AI: {candidate.ai_notes}</Text>
                  )}
                  {candidate.notes && (
                    <Text fontSize="sm" color="gray.600">Catatan: {candidate.notes}</Text>
                  )}
                  {candidate.excerpt && (
                    <Text fontSize="xs" color="gray.500" fontStyle="italic">
                      "{candidate.excerpt}"
                    </Text>
                  )}
                  {candidate.import_error && (
                    <Text fontSize="sm" color="red.600">Error: {candidate.import_error}</Text>
                  )}
                  {candidate.imported_order_id && (
                    <Text fontSize="sm">
                      <b>Order:</b>{' '}
                      <ChakraLink asChild color="blue.600" textDecoration="underline">
                        <RouterLink to={`/admin/orders/${candidate.imported_order_id}`}>
                          {candidate.imported_order?.order_number || `#${candidate.imported_order_id}`}
                        </RouterLink>
                      </ChakraLink>
                      {candidate.rolled_back_at ? ' (sudah di-rollback)' : ''}
                    </Text>
                  )}

                  <HStack gap={2} mt={2} wrap="wrap">
                    {candidate.status !== 'imported' && (
                      <Button size="xs" variant="outline" onClick={() => openEdit(candidate)}>
                        <FiEdit3 /> Review / Edit
                      </Button>
                    )}
                    {!['imported', 'rejected', 'duplicate', 'superseded'].includes(candidate.status) && (
                      <Button
                        size="xs"
                        colorPalette="green"
                        variant="outline"
                        onClick={() => runAction(candidate, 'approve')}
                      >
                        <FiCheck /> Setujui
                      </Button>
                    )}
                    {!['imported', 'rejected', 'duplicate', 'superseded'].includes(candidate.status) && (
                      <Button size="xs" colorPalette="red" variant="outline" onClick={() => handleReject(candidate)}>
                        <FiX /> Tolak
                      </Button>
                    )}
                    {!['imported', 'rejected', 'duplicate', 'superseded'].includes(candidate.status) && (
                      <Button
                        size="xs"
                        colorPalette="purple"
                        variant="outline"
                        onClick={() =>
                          confirmAction(candidate, 'duplicate', 'Tandai kandidat ini sebagai duplikat?')
                        }
                      >
                        <FiCopy /> Duplikat
                      </Button>
                    )}
                    {!['imported', 'rejected', 'duplicate', 'superseded'].includes(candidate.status) && (
                      <Button
                        size="xs"
                        colorPalette="blue"
                        onClick={() =>
                          confirmAction(
                            candidate,
                            'import',
                            'Import kandidat ini menjadi pesanan? Stok akan dikurangi sesuai item.'
                          )
                        }
                      >
                        <FiDownload /> Import ke Pesanan
                      </Button>
                    )}
                    {candidate.status === 'imported' && (
                      <Button
                        size="xs"
                        colorPalette="orange"
                        variant="outline"
                        onClick={() =>
                          confirmAction(
                            candidate,
                            'rollback',
                            'Batalkan import? Pesanan akan dibatalkan dan stok dikembalikan.'
                          )
                        }
                      >
                        <FiRotateCcw /> Batalkan Import
                      </Button>
                    )}
                    {candidate.status !== 'imported' && (
                      <Button
                        size="xs"
                        colorPalette="red"
                        variant="ghost"
                        onClick={() => handleDeleteCandidate(candidate)}
                      >
                        <FiTrash2 /> Hapus
                      </Button>
                    )}
                  </HStack>
                </Stack>
              </Card.Body>
            </Card.Root>
          ))}
        </Stack>
      )}

      <DialogRoot
        open={!!selected}
        onOpenChange={(e) => {
          if (!e.open) {
            setSelected(null);
            setSelectedItemIds([]);
            setMoveTargetId('');
          }
        }}
        size="xl"
      >
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Review Kandidat #{selected?.id}</DialogTitle>
          </DialogHeader>
          <DialogBody>
            {selected && (
              <Stack gap={4}>
                <HStack gap={4} wrap="wrap">
                  <Box flex="1" minW="220px" position="relative">
                    <Text fontSize="sm" fontWeight="medium" mb={1}>Nama Pemesan</Text>
                    <Input
                      value={selected.checkout_name || ''}
                      onChange={(e) => handleCandidateNameChange(e.target.value)}
                      onBlur={() => setTimeout(() => setSuggestionField(null), 200)}
                      placeholder="Nama pemesan"
                      autoComplete="off"
                    />
                    {suggestionField === 'name' && memberResults.length > 0 && (
                      <Box
                        position="absolute"
                        top="100%"
                        left={0}
                        right={0}
                        zIndex={20}
                        bg="white"
                        borderWidth="1px"
                        borderRadius="md"
                        boxShadow="md"
                        maxH="200px"
                        overflowY="auto"
                      >
                        {memberResults.map((member, idx) => (
                          <Box
                            key={idx}
                            p={2}
                            _hover={{ bg: 'gray.100', cursor: 'pointer' }}
                            onClick={() => selectMemberSuggestion(member)}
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
                  <Box flex="1" minW="220px" position="relative">
                    <Text fontSize="sm" fontWeight="medium" mb={1}>Nomor HP</Text>
                    <Input
                      value={selected.phone_number || ''}
                      onChange={(e) => handleCandidatePhoneChange(e.target.value)}
                      onBlur={() => setTimeout(() => setSuggestionField(null), 200)}
                      placeholder="08xxxxxxxxxx"
                      autoComplete="off"
                    />
                    {suggestionField === 'phone' && memberResults.length > 0 && (
                      <Box
                        position="absolute"
                        top="100%"
                        left={0}
                        right={0}
                        zIndex={20}
                        bg="white"
                        borderWidth="1px"
                        borderRadius="md"
                        boxShadow="md"
                        maxH="200px"
                        overflowY="auto"
                      >
                        {memberResults.map((member, idx) => (
                          <Box
                            key={idx}
                            p={2}
                            _hover={{ bg: 'gray.100', cursor: 'pointer' }}
                            onClick={() => selectMemberSuggestion(member)}
                          >
                            <Text fontWeight="bold" fontSize="sm">
                              {member.phone_number || 'Tidak ada nomor'}
                            </Text>
                            <Text fontSize="xs" color="gray.600">
                              {member.name} - {member.qobilah || ''}
                            </Text>
                          </Box>
                        ))}
                      </Box>
                    )}
                  </Box>
                </HStack>
                <HStack gap={4} wrap="wrap">
                  <Box flex="1" minW="200px">
                    <Text fontSize="sm" fontWeight="medium" mb={1}>Qobilah</Text>
                    <NativeSelect.Root>
                      <NativeSelect.Field
                        value={selected.qobilah || ''}
                        onChange={(e) => updateSelected('qobilah', e.target.value || null)}
                      >
                        <option value="">-- Pilih Qobilah --</option>
                        {selected.qobilah && !QOBILAHS.includes(selected.qobilah) && (
                          <option value={selected.qobilah}>{selected.qobilah}</option>
                        )}
                        {QOBILAHS.map((q) => (
                          <option key={q} value={q}>{q}</option>
                        ))}
                      </NativeSelect.Field>
                    </NativeSelect.Root>
                  </Box>
                  <Box flex="1" minW="200px">
                    <Text fontSize="sm" fontWeight="medium" mb={1}>Metode Pembayaran</Text>
                    <NativeSelect.Root>
                      <NativeSelect.Field
                        value={selected.payment_method || ''}
                        onChange={(e) => updateSelected('payment_method', e.target.value || null)}
                      >
                        <option value="">-- Pilih --</option>
                        <option value="transfer">Transfer</option>
                        <option value="cash">Cash</option>
                      </NativeSelect.Field>
                    </NativeSelect.Root>
                  </Box>
                </HStack>

                <Box>
                  <Text fontSize="sm" fontWeight="medium" mb={1}>Catatan</Text>
                  <Textarea
                    rows={2}
                    value={selected.notes || ''}
                    onChange={(e) => updateSelected('notes', e.target.value)}
                  />
                </Box>

                <HStack justify="space-between" align="center" wrap="wrap">
                  <Text fontWeight="semibold">Item Pesanan</Text>
                  {selected.status !== 'imported' && (selected.items || []).length > 0 && (
                    <Checkbox.Root
                      checked={
                        selectedItemIds.length > 0 &&
                        selectedItemIds.length === (selected.items || []).length
                      }
                      onCheckedChange={(e) =>
                        setSelectedItemIds(
                          e.checked ? (selected.items || []).map((it: any) => it.id) : []
                        )
                      }
                    >
                      <Checkbox.HiddenInput />
                      <Checkbox.Control><Checkbox.Indicator /></Checkbox.Control>
                      <Checkbox.Label fontSize="sm">Pilih semua item</Checkbox.Label>
                    </Checkbox.Root>
                  )}
                </HStack>
                <Text fontSize="xs" color="gray.500">
                  Centang item yang termasuk dalam satu pesanan, lalu pindahkan ke pesanan yang ada atau jadikan pesanan baru.
                </Text>

                {selected.status !== 'imported' && selectedItemIds.length > 0 && (
                  <Box p={3} borderWidth="1px" borderRadius="md" bg="blue.50">
                    <Stack gap={2}>
                      <Text fontWeight="medium" fontSize="sm">
                        {selectedItemIds.length} item dipilih
                      </Text>
                      <HStack gap={2} wrap="wrap" align="flex-end">
                        <Box flex="1" minW="220px">
                          <Text fontSize="xs" mb={1} fontWeight="medium">Pindahkan ke</Text>
                          <NativeSelect.Root size="sm">
                            <NativeSelect.Field
                              value={moveTargetId}
                              onChange={(e) => setMoveTargetId(e.target.value)}
                            >
                              <option value="">— Jadikan pesanan baru —</option>
                              {candidates
                                .filter(
                                  (c: any) =>
                                    c.id !== selected.id &&
                                    !['imported', 'superseded'].includes(c.status) &&
                                    String(c.group_id || '') === String(selected.group_id || '') &&
                                    String(c.candidate_date || '').slice(0, 10) ===
                                      String(selected.candidate_date || '').slice(0, 10)
                                )
                                .map((c: any) => (
                                  <option key={c.id} value={c.id}>
                                    #{c.id} – {c.checkout_name || 'Tanpa nama'} ({(c.items || []).length} item)
                                  </option>
                                ))}
                            </NativeSelect.Field>
                          </NativeSelect.Root>
                        </Box>
                        <Button size="sm" colorPalette="blue" onClick={handleMoveItems} loading={moving}>
                          Terapkan Pemindahan
                        </Button>
                      </HStack>
                      <Text fontSize="xs" color="gray.500">
                        Simpan dulu perubahan produk/varian bila baru diedit sebelum memindahkan item.
                      </Text>
                    </Stack>
                  </Box>
                )}

                {(selected.items || []).map((item: any, index: number) => {
                  const product = products.find((p) => p.id === item.product_id);
                  const variants = product?.variants || [];
                  return (
                    <Box key={item.id} p={3} borderWidth="1px" borderRadius="md">
                      <Stack gap={2}>
                        <HStack justify="space-between" align="center" wrap="wrap">
                          <Checkbox.Root
                            checked={selectedItemIds.includes(item.id)}
                            onCheckedChange={(e) => toggleItemSelection(item.id, !!e.checked)}
                          >
                            <Checkbox.HiddenInput />
                            <Checkbox.Control><Checkbox.Indicator /></Checkbox.Control>
                            <Checkbox.Label fontSize="xs" fontWeight="medium">
                              Pilih item untuk dipindah / digabung
                            </Checkbox.Label>
                          </Checkbox.Root>
                          {item.recipient_name && (
                            <Text fontSize="xs" color="gray.500">
                              Penerima: {item.recipient_name}
                            </Text>
                          )}
                        </HStack>
                        <HStack gap={3} wrap="wrap" align="flex-end">
                          <Box flex="1" minW="220px">
                            <Text fontSize="xs" fontWeight="medium" mb={1}>Produk</Text>
                            <NativeSelect.Root size="sm">
                              <NativeSelect.Field
                                value={item.product_id || ''}
                                onChange={(e) =>
                                  updateItemProduct(
                                    index,
                                    e.target.value ? Number(e.target.value) : null
                                  )
                                }
                              >
                                <option value="">-- Pilih Produk --</option>
                                {products.map((p) => (
                                  <option key={p.id} value={p.id}>{p.name}</option>
                                ))}
                              </NativeSelect.Field>
                            </NativeSelect.Root>
                            {!item.product_id && item.matched_name && (
                              <Text fontSize="xs" color="orange.600" mt={1}>
                                Teks AI: {item.matched_name}
                              </Text>
                            )}
                          </Box>
                          <Box w="70px">
                            <Text fontSize="xs" fontWeight="medium" mb={1}>Qty</Text>
                            <Input
                              size="sm"
                              type="number"
                              min={1}
                              value={item.quantity || 1}
                              onChange={(e) =>
                                updateSelectedItem(index, 'quantity', Number(e.target.value) || 1)
                              }
                            />
                          </Box>
                          <Box flex="1" minW="180px">
                            <Text fontSize="xs" fontWeight="medium" mb={1}>Nama Penerima</Text>
                            <Input
                              size="sm"
                              value={item.recipient_name || ''}
                              onChange={(e) =>
                                updateSelectedItem(index, 'recipient_name', e.target.value)
                              }
                            />
                          </Box>
                        </HStack>

                        {variants.length > 0 && (
                          <Box>
                            <Text fontSize="xs" fontWeight="medium" mb={1}>
                              Varian (pilih satu per tipe)
                            </Text>
                            <Stack gap={3}>
                              {Object.entries(
                                variants.reduce((acc: Record<string, any[]>, v: any) => {
                                  const type = v.type || 'General';
                                  if (!acc[type]) acc[type] = [];
                                  acc[type].push(v);
                                  return acc;
                                }, {})
                              ).map(([type, variantsOfType]) => (
                                <Box key={type}>
                                  <Text fontSize="xs" color="gray.600" mb={1}>{type}</Text>
                                  <HStack gap={2} wrap="wrap">
                                    {(variantsOfType as any[]).map((variant: any) => {
                                      const isSelected = (item.variant_ids || []).includes(variant.id);
                                      return (
                                        <Button
                                          key={variant.id}
                                          size="xs"
                                          variant={isSelected ? 'solid' : 'outline'}
                                          colorPalette={isSelected ? 'teal' : 'gray'}
                                          onClick={() => toggleVariantForItem(index, variant)}
                                        >
                                          {variant.name}
                                        </Button>
                                      );
                                    })}
                                  </HStack>
                                </Box>
                              ))}
                            </Stack>
                          </Box>
                        )}
                        {item.sku && (
                          <Text fontSize="xs" color="gray.500">SKU terdeteksi: {item.sku}</Text>
                        )}
                      </Stack>
                    </Box>
                  );
                })}

                {selected.duplicate_flag && (
                  <Text fontSize="sm" color="red.600">{selected.duplicate_reason}</Text>
                )}
                {selected.ai_notes && (
                  <Text fontSize="sm" color="orange.700">Catatan AI: {selected.ai_notes}</Text>
                )}
              </Stack>
            )}
          </DialogBody>
          <DialogFooter>
            <DialogActionTrigger asChild>
              <Button variant="outline">Tutup</Button>
            </DialogActionTrigger>
            <Button colorPalette="blue" onClick={handleSaveSelected} loading={saving}>
              Simpan Perubahan
            </Button>
          </DialogFooter>
        </DialogContent>
      </DialogRoot>
    </Box>
  );
};

export default AdminChatOrders;
