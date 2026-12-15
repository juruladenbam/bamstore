import React, { useEffect, useState } from 'react';
import {
  Box,
  Button,
  Card,
  Checkbox,
  HStack,
  Heading,
  Input,
  NativeSelect,
  Separator,
  Stack,
  Switch,
  Text,
  Textarea,
  Badge,
} from '@chakra-ui/react';
import { FiCopy, FiRefreshCw, FiSave, FiSend, FiCheckCircle, FiAlertCircle } from 'react-icons/fi';
import client from '../../api/client';
import { toaster } from '../ui/toaster';

interface MonitoredProduct {
  product_id: number;
  aliases: string;
}

interface TestResult {
  success: boolean;
  message: string;
  detail?: unknown;
}

const SECRET_FIELDS = ['wablas_token', 'wablas_secret_key', 'ai_api_key'] as const;

const WablasIntegrationSettings: React.FC<{ onChanged?: () => void }> = ({ onChanged }) => {
  const [form, setForm] = useState<any>({
    wablas_enabled: false,
    wablas_token: '',
    wablas_secret_key: '',
    wablas_base_url: 'https://jogja.wablas.com',
    wablas_public_url: '',
    wablas_message_template: '',
    ai_enabled: false,
    ai_provider: 'gemini',
    ai_api_key: '',
    ai_model: 'gemini-3.8-flash',
    ai_redact_phone: true,
    ai_redact_name: false,
    ai_redact_qobilah: false,
    ai_schedule_time: '23:55',
    ai_timezone: 'Asia/Jakarta',
    message_retention_days: 60,
  });
  const [hasSecret, setHasSecret] = useState<Record<string, boolean>>({});
  const [webhookUrl, setWebhookUrl] = useState('');
  const [products, setProducts] = useState<any[]>([]);
  const [groups, setGroups] = useState<any[]>([]);
  const [deviceStatus, setDeviceStatus] = useState<any>(null);
  const [monitored, setMonitored] = useState<MonitoredProduct[]>([]);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [testing, setTesting] = useState<string | null>(null);
  const [testResults, setTestResults] = useState<Record<string, TestResult>>({});

  const applySettingsResponse = (data: any) => {
    const settings = data?.settings || {};
    const nextForm: any = { ...form };
    Object.keys(settings).forEach((key) => {
      if ((SECRET_FIELDS as readonly string[]).includes(key)) return;
      nextForm[key] = settings[key];
    });
    SECRET_FIELDS.forEach((key) => {
      nextForm[key] = '';
    });
    setForm(nextForm);
    setHasSecret({
      wablas_token: !!settings.has_wablas_token,
      wablas_secret_key: !!settings.has_wablas_secret_key,
      ai_api_key: !!settings.has_ai_api_key,
    });
    setWebhookUrl(data?.webhook_url || '');
    setMonitored(Array.isArray(settings.wablas_monitored_products) ? settings.wablas_monitored_products : []);
  };

  const fetchSettings = async () => {
    try {
      const res = await client.get('/admin/integration-settings');
      applySettingsResponse(res.data);
    } catch (error: any) {
      console.error(error);
      toaster.create({
        title: 'Gagal mengambil pengaturan integrasi',
        description: error?.response?.data?.message,
        type: 'error',
      });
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

  const fetchGroups = async () => {
    try {
      const res = await client.get('/admin/wablas/groups');
      setGroups(Array.isArray(res.data?.groups) ? res.data.groups : []);
      setDeviceStatus(res.data?.device_status || null);
    } catch (error) {
      console.error(error);
    }
  };

  useEffect(() => {
    Promise.all([fetchSettings(), fetchProducts(), fetchGroups()]).finally(() => setLoading(false));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const updateField = (key: string, value: any) => {
    setForm((prev: any) => ({ ...prev, [key]: value }));
  };

  const toggleProduct = (productId: number, checked: boolean) => {
    setMonitored((prev) => {
      if (checked) {
        if (prev.some((p) => p.product_id === productId)) return prev;
        return [...prev, { product_id: productId, aliases: '' }];
      }
      return prev.filter((p) => p.product_id !== productId);
    });
  };

  const updateAlias = (productId: number, value: string) => {
    setMonitored((prev) =>
      prev.map((p) => (p.product_id === productId ? { ...p, aliases: value } : p))
    );
  };

  const handleSave = async () => {
    setSaving(true);
    try {
      const payload: Record<string, any> = {
        wablas_enabled: !!form.wablas_enabled,
        wablas_base_url: form.wablas_base_url,
        wablas_public_url: form.wablas_public_url || '',
        wablas_message_template: form.wablas_message_template || '',
        wablas_monitored_products: monitored,
        ai_enabled: !!form.ai_enabled,
        ai_provider: form.ai_provider || 'gemini',
        ai_model: form.ai_model || 'gemini-3.8-flash',
        ai_redact_phone: !!form.ai_redact_phone,
        ai_redact_name: !!form.ai_redact_name,
        ai_redact_qobilah: !!form.ai_redact_qobilah,
        ai_schedule_time: form.ai_schedule_time || '23:55',
        ai_timezone: form.ai_timezone || 'Asia/Jakarta',
        message_retention_days: Number(form.message_retention_days) || 60,
      };
      SECRET_FIELDS.forEach((key) => {
        if (form[key]) payload[key] = form[key];
      });

      const res = await client.post('/admin/integration-settings', payload);
      applySettingsResponse(res.data);
      onChanged?.();
      toaster.create({ title: 'Pengaturan integrasi berhasil disimpan', type: 'success' });
    } catch (error: any) {
      console.error(error);
      const message = error?.response?.data?.message || 'Gagal menyimpan pengaturan integrasi';
      toaster.create({ title: 'Gagal', description: message, type: 'error' });
    } finally {
      setSaving(false);
    }
  };

  const runTest = async (type: 'wablas' | 'gemini' | 'register') => {
    setTesting(type);
    try {
      const url =
        type === 'wablas'
          ? '/admin/integration-settings/test-wablas'
          : type === 'gemini'
            ? '/admin/integration-settings/test-gemini'
            : '/admin/integration-settings/register-webhook';
      const payload: Record<string, any> = {};
      if (type === 'wablas' || type === 'register') {
        if (form.wablas_token) payload.wablas_token = form.wablas_token;
        if (form.wablas_secret_key) payload.wablas_secret_key = form.wablas_secret_key;
        if (form.wablas_base_url) payload.wablas_base_url = form.wablas_base_url;
        if (form.wablas_public_url !== undefined) payload.wablas_public_url = form.wablas_public_url;
      }
      if (type === 'gemini') {
        if (form.ai_api_key) payload.ai_api_key = form.ai_api_key;
        if (form.ai_model) payload.ai_model = form.ai_model;
      }

      const res = await client.post(url, payload);
      setTestResults((prev) => ({
        ...prev,
        [type]: {
          success: true,
          message: res.data?.message || 'Berhasil',
          detail: res.data?.data || res.data?.sample_response || res.data?.webhook_url || res.data?.model,
        },
      }));
      toaster.create({ title: res.data?.message || 'Berhasil', type: 'success' });
    } catch (error: any) {
      const message = error?.response?.data?.message || 'Gagal terhubung';
      setTestResults((prev) => ({ ...prev, [type]: { success: false, message } }));
      toaster.create({ title: 'Gagal', description: message, type: 'error' });
    } finally {
      setTesting(null);
    }
  };

  const toggleGroup = async (group: any, active: boolean) => {
    setGroups((prev) => prev.map((g) => (g.id === group.id ? { ...g, is_active: active } : g)));
    try {
      await client.put(`/admin/wablas/groups/${group.id}`, { is_active: active });
      onChanged?.();
      toaster.create({
        title: active ? 'Grup diaktifkan' : 'Grup dinonaktifkan',
        type: 'success',
      });
    } catch (error: any) {
      setGroups((prev) => prev.map((g) => (g.id === group.id ? { ...g, is_active: group.is_active } : g)));
      toaster.create({
        title: 'Gagal memperbarui grup',
        description: error?.response?.data?.message,
        type: 'error',
      });
    }
  };

  const renderTestResult = (key: string) => {
    const result = testResults[key];
    if (!result) return null;
    return (
      <HStack gap={2} mt={2} color={result.success ? 'green.600' : 'red.600'} fontSize="sm">
        {result.success ? <FiCheckCircle /> : <FiAlertCircle />}
        <Text>
          {result.message}
          {result.detail && typeof result.detail === 'string' ? ` — ${result.detail}` : ''}
        </Text>
      </HStack>
    );
  };

  if (loading) {
    return (
      <Card.Root>
        <Card.Body>
          <Text color="gray.500">Memuat pengaturan integrasi...</Text>
        </Card.Body>
      </Card.Root>
    );
  }

  return (
    <Stack gap={6}>
      {/* Wablas Settings */}
      <Card.Root>
        <Card.Body>
          <Stack gap={4}>
            <HStack justify="space-between" align="flex-start">
              <Box>
                <Heading size="md">Integrasi Wablas</Heading>
                <Text fontSize="sm" color="gray.500">
                  Koneksi WhatsApp gateway untuk menerima pesan grup. Token dan secret disimpan terenkripsi di server.
                </Text>
              </Box>
              <HStack gap={2}>
                {deviceStatus && (
                  <Badge colorPalette={deviceStatus.status === 'connected' ? 'green' : 'red'}>
                    Device: {deviceStatus.status || '-'}
                  </Badge>
                )}
                <Switch.Root
                  checked={!!form.wablas_enabled}
                  onCheckedChange={(e) => updateField('wablas_enabled', !!e.checked)}
                  colorPalette="teal"
                >
                  <Switch.HiddenInput />
                  <Switch.Control><Switch.Thumb /></Switch.Control>
                </Switch.Root>
              </HStack>
            </HStack>

            <HStack gap={4} align="flex-start" wrap="wrap">
              <Box flex="1" minW="240px">
                <Text fontWeight="medium" mb={1}>Token</Text>
                <Input
                  type="password"
                  value={form.wablas_token}
                  onChange={(e) => updateField('wablas_token', e.target.value)}
                  placeholder={hasSecret.wablas_token ? '•••••••• (tersimpan)' : 'Token perangkat Wablas'}
                />
              </Box>
              <Box flex="1" minW="240px">
                <Text fontWeight="medium" mb={1}>Secret Key</Text>
                <Input
                  type="password"
                  value={form.wablas_secret_key}
                  onChange={(e) => updateField('wablas_secret_key', e.target.value)}
                  placeholder={hasSecret.wablas_secret_key ? '•••••••• (tersimpan)' : 'Secret key perangkat'}
                />
              </Box>
            </HStack>

            <HStack gap={4} align="flex-start" wrap="wrap">
              <Box flex="1" minW="240px">
                <Text fontWeight="medium" mb={1}>Base URL Wablas</Text>
                <Input
                  value={form.wablas_base_url}
                  onChange={(e) => updateField('wablas_base_url', e.target.value)}
                  placeholder="https://jogja.wablas.com"
                />
              </Box>
              <Box flex="1" minW="240px">
                <Text fontWeight="medium" mb={1}>Public URL (opsional)</Text>
                <Input
                  value={form.wablas_public_url}
                  onChange={(e) => updateField('wablas_public_url', e.target.value)}
                  placeholder="Kosongkan untuk memakai APP_URL"
                />
              </Box>
            </HStack>

            <HStack gap={2} wrap="wrap">
              <Button variant="outline" onClick={() => runTest('wablas')} loading={testing === 'wablas'}>
                <FiSend /> Test Koneksi Wablas
              </Button>
              <Button variant="outline" onClick={() => runTest('register')} loading={testing === 'register'}>
                <FiSend /> Daftarkan Webhook
              </Button>
            </HStack>
            {renderTestResult('wablas')}
            {renderTestResult('register')}

            <Box>
              <Text fontWeight="medium" mb={1}>Webhook URL</Text>
              <HStack>
                <Input value={webhookUrl} readOnly fontFamily="mono" fontSize="sm" />
                <Button
                  variant="outline"
                  onClick={() => {
                    navigator.clipboard.writeText(webhookUrl);
                    toaster.create({ title: 'Webhook URL disalin', type: 'success' });
                  }}
                >
                  <FiCopy />
                </Button>
              </HStack>
              <Text fontSize="xs" color="gray.500" mt={1}>
                Aktifkan "Get Incoming Message" pada device Wablas dan daftarkan URL ini sebagai Webhook URL for Inbound Message.
              </Text>
            </Box>

            <Separator />

            <Box>
              <HStack justify="space-between" mb={2}>
                <Heading size="sm">Grup WhatsApp Terdeteksi</Heading>
                <Button size="xs" variant="ghost" onClick={fetchGroups}>
                  <FiRefreshCw /> Refresh
                </Button>
              </HStack>
              <Text fontSize="sm" color="gray.500" mb={2}>
                Grup otomatis terdeteksi saat ada pesan masuk. Aktifkan grup yang ingin dipantau dan diringkas.
              </Text>
              {groups.length === 0 ? (
                <Text fontSize="sm" color="gray.500" p={3} borderWidth="1px" borderRadius="md">
                  Belum ada grup terdeteksi. Pastikan webhook sudah terdaftar dan ada pesan masuk ke grup.
                </Text>
              ) : (
                <Stack gap={2}>
                  {groups.map((group) => (
                    <HStack
                      key={group.id}
                      justify="space-between"
                      p={3}
                      borderWidth="1px"
                      borderRadius="md"
                    >
                      <Box>
                        <Text fontWeight="medium">{group.name || '(Tanpa nama)'}</Text>
                        <Text fontSize="xs" color="gray.500" fontFamily="mono">{group.group_id}</Text>
                        <Text fontSize="xs" color="gray.500">
                          {group.messages_count || 0} pesan tersimpan
                          {group.last_seen_at ? ` • terakhir ${new Date(group.last_seen_at).toLocaleString()}` : ''}
                        </Text>
                      </Box>
                      <Switch.Root
                        checked={!!group.is_active}
                        onCheckedChange={(e) => toggleGroup(group, !!e.checked)}
                        colorPalette="teal"
                      >
                        <Switch.HiddenInput />
                        <Switch.Control><Switch.Thumb /></Switch.Control>
                      </Switch.Root>
                    </HStack>
                  ))}
                </Stack>
              )}
            </Box>
          </Stack>
        </Card.Body>
      </Card.Root>

      {/* AI Settings */}
      <Card.Root>
        <Card.Body>
          <Stack gap={4}>
            <HStack justify="space-between" align="flex-start">
              <Box>
                <Heading size="md">Integrasi AI (Gemini)</Heading>
                <Text fontSize="sm" color="gray.500">
                  AI merangkum chat grup harian menjadi kandidat pesanan. API key dapat diperoleh gratis dari Google AI Studio.
                </Text>
              </Box>
              <Switch.Root
                checked={!!form.ai_enabled}
                onCheckedChange={(e) => updateField('ai_enabled', !!e.checked)}
                colorPalette="teal"
              >
                <Switch.HiddenInput />
                <Switch.Control><Switch.Thumb /></Switch.Control>
              </Switch.Root>
            </HStack>

            <HStack gap={4} align="flex-start" wrap="wrap">
              <Box flex="1" minW="200px">
                <Text fontWeight="medium" mb={1}>Provider</Text>
                <NativeSelect.Root>
                  <NativeSelect.Field
                    value={form.ai_provider}
                    onChange={(e) => updateField('ai_provider', e.target.value)}
                  >
                    <option value="gemini">Google Gemini</option>
                  </NativeSelect.Field>
                </NativeSelect.Root>
              </Box>
              <Box flex="1" minW="200px">
                <Text fontWeight="medium" mb={1}>Model</Text>
                <Input
                  value={form.ai_model}
                  onChange={(e) => updateField('ai_model', e.target.value)}
                  placeholder="gemini-3.8-flash"
                />
              </Box>
            </HStack>

            <Box>
              <Text fontWeight="medium" mb={1}>API Key Gemini</Text>
              <Input
                type="password"
                value={form.ai_api_key}
                onChange={(e) => updateField('ai_api_key', e.target.value)}
                placeholder={hasSecret.ai_api_key ? '•••••••• (tersimpan)' : 'AIza...'}
              />
            </Box>

            <Button variant="outline" w="fit-content" onClick={() => runTest('gemini')} loading={testing === 'gemini'}>
              <FiSend /> Test Koneksi Gemini
            </Button>
            {renderTestResult('gemini')}

            <Separator />

            <Heading size="sm">Privasi & Redaksi</Heading>
            <HStack gap={6} wrap="wrap">
              <HStack>
                <Switch.Root
                  checked={!!form.ai_redact_phone}
                  onCheckedChange={(e) => updateField('ai_redact_phone', !!e.checked)}
                  colorPalette="teal"
                >
                  <Switch.HiddenInput />
                  <Switch.Control><Switch.Thumb /></Switch.Control>
                </Switch.Root>
                <Text>Sembunyikan nomor HP</Text>
              </HStack>
              <HStack>
                <Switch.Root
                  checked={!!form.ai_redact_name}
                  onCheckedChange={(e) => updateField('ai_redact_name', !!e.checked)}
                  colorPalette="teal"
                >
                  <Switch.HiddenInput />
                  <Switch.Control><Switch.Thumb /></Switch.Control>
                </Switch.Root>
                <Text>Sembunyikan nama pengirim</Text>
              </HStack>
              <HStack>
                <Switch.Root
                  checked={!!form.ai_redact_qobilah}
                  onCheckedChange={(e) => updateField('ai_redact_qobilah', !!e.checked)}
                  colorPalette="teal"
                >
                  <Switch.HiddenInput />
                  <Switch.Control><Switch.Thumb /></Switch.Control>
                </Switch.Root>
                <Text>Sembunyikan nama qobilah</Text>
              </HStack>
            </HStack>
            <Text fontSize="xs" color="gray.500">
              Nomor HP dan data yang disamarkan akan diganti token sebelum dikirim ke AI, lalu dikembalikan di server saat menyimpan hasil.
            </Text>

            <Separator />

            <Heading size="sm">Jadwal & Template</Heading>
            <HStack gap={4} align="flex-start" wrap="wrap">
              <Box w="160px">
                <Text fontWeight="medium" mb={1}>Jam ringkasan</Text>
                <Input
                  type="time"
                  value={form.ai_schedule_time}
                  onChange={(e) => updateField('ai_schedule_time', e.target.value)}
                />
              </Box>
              <Box w="220px">
                <Text fontWeight="medium" mb={1}>Timezone</Text>
                <Input
                  value={form.ai_timezone}
                  onChange={(e) => updateField('ai_timezone', e.target.value)}
                  placeholder="Asia/Jakarta"
                />
              </Box>
              <Box w="200px">
                <Text fontWeight="medium" mb={1}>Retensi pesan (hari)</Text>
                <Input
                  type="number"
                  min={1}
                  max={365}
                  value={form.message_retention_days}
                  onChange={(e) => updateField('message_retention_days', e.target.value)}
                />
              </Box>
            </HStack>

            <Box>
              <Text fontWeight="medium" mb={1}>Template pesan grup (opsional)</Text>
              <Textarea
                value={form.wablas_message_template}
                onChange={(e) => updateField('wablas_message_template', e.target.value)}
                placeholder="Tempel format template pesanan yang biasa dipakai anggota grup..."
                rows={5}
              />
              <Text fontSize="xs" color="gray.500" mt={1}>
                Template membantu AI memahami format resmi, tetapi pesan bebas tanpa template tetap akan diekstrak.
              </Text>
            </Box>
          </Stack>
        </Card.Body>
      </Card.Root>

      {/* Monitored Products */}
      <Card.Root>
        <Card.Body>
          <Stack gap={4}>
            <Box>
              <Heading size="md">Produk yang Dipantau</Heading>
              <Text fontSize="sm" color="gray.500">
                Pilih produk merchandise yang ingin dideteksi dari chat. Alias dipisah dengan koma (misal: kaos angkatan, jersey).
              </Text>
            </Box>

            {products.length === 0 ? (
              <Text fontSize="sm" color="gray.500">Belum ada produk.</Text>
            ) : (
              <Stack gap={2} maxH="360px" overflowY="auto" pr={2}>
                {products.map((product) => {
                  const selected = monitored.some((m) => m.product_id === product.id);
                  return (
                    <Box key={product.id} p={3} borderWidth="1px" borderRadius="md">
                      <HStack justify="space-between" align="flex-start">
                        <Checkbox.Root
                          checked={selected}
                          onCheckedChange={(e) => toggleProduct(product.id, !!e.checked)}
                        >
                          <Checkbox.HiddenInput />
                          <Checkbox.Control><Checkbox.Indicator /></Checkbox.Control>
                          <Checkbox.Label>
                            <Text fontWeight="medium">{product.name}</Text>
                            <Text fontSize="xs" color="gray.500">
                              {product.skus?.length ? `SKU: ${product.skus.map((s: any) => s.sku).filter(Boolean).join(', ')}` : 'Tanpa SKU'}
                            </Text>
                          </Checkbox.Label>
                        </Checkbox.Root>
                        {product.is_active === false && <Badge colorPalette="gray">Nonaktif</Badge>}
                      </HStack>
                      {selected && (
                        <Box mt={2} pl={6}>
                          <Input
                            size="sm"
                            value={monitored.find((m) => m.product_id === product.id)?.aliases || ''}
                            onChange={(e) => updateAlias(product.id, e.target.value)}
                            placeholder="Alias dipisah koma, misal: kaos angkatan, jersey"
                          />
                        </Box>
                      )}
                    </Box>
                  );
                })}
              </Stack>
            )}
          </Stack>
        </Card.Body>
        <Card.Footer justifyContent="flex-end">
          <Button colorPalette="blue" onClick={handleSave} loading={saving}>
            <FiSave /> Simpan Pengaturan Integrasi
          </Button>
        </Card.Footer>
      </Card.Root>
    </Stack>
  );
};

export default WablasIntegrationSettings;
