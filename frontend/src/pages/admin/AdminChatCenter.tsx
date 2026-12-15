import React, { useCallback, useEffect, useState } from 'react';
import { Badge, Box, Button, Card, HStack, Heading, Stack, Text } from '@chakra-ui/react';
import { FiBookOpen, FiCheckCircle, FiAlertCircle, FiEdit3, FiSettings, FiRefreshCw } from 'react-icons/fi';
import client from '../../api/client';
import AdminChatSummaries from './AdminChatSummaries';
import AdminChatOrders from './AdminChatOrders';
import WablasIntegrationSettings from '../../components/admin/WablasIntegrationSettings';

type TabKey = 'summaries' | 'orders' | 'settings';

interface SetupStatus {
  wablasReady: boolean;
  aiReady: boolean;
  activeGroups: number;
  monitoredProducts: number;
}

const AdminChatCenter: React.FC = () => {
  const [tab, setTab] = useState<TabKey>('summaries');
  const [focusCandidateId, setFocusCandidateId] = useState<number | null>(null);
  const [status, setStatus] = useState<SetupStatus>({
    wablasReady: false,
    aiReady: false,
    activeGroups: 0,
    monitoredProducts: 0,
  });

  const fetchStatus = useCallback(async () => {
    try {
      const [settingsRes, groupsRes] = await Promise.all([
        client.get('/admin/integration-settings'),
        client.get('/admin/wablas/groups'),
      ]);
      const s = settingsRes.data?.settings || {};
      const groups = Array.isArray(groupsRes.data?.groups) ? groupsRes.data.groups : [];
      setStatus({
        wablasReady: !!s.wablas_enabled && !!s.has_wablas_token,
        aiReady: !!s.ai_enabled && !!s.has_ai_api_key,
        activeGroups: groups.filter((g: any) => g.is_active).length,
        monitoredProducts: Array.isArray(s.wablas_monitored_products)
          ? s.wablas_monitored_products.length
          : 0,
      });
    } catch {
      // Status is best-effort; a user may lack settings permission.
    }
  }, []);

  useEffect(() => {
    fetchStatus();
  }, [tab, fetchStatus]);

  const openReview = (candidateId: number) => {
    setFocusCandidateId(candidateId);
    setTab('orders');
  };

  const StepBadge: React.FC<{ done: boolean; label: string }> = ({ done, label }) => (
    <Badge colorPalette={done ? 'green' : 'orange'} variant="subtle">
      {done ? <FiCheckCircle style={{ display: 'inline', marginRight: 4 }} /> : <FiAlertCircle style={{ display: 'inline', marginRight: 4 }} />}
      {label}
    </Badge>
  );

  const tabs: { key: TabKey; label: string; icon: React.ReactNode }[] = [
    { key: 'summaries', label: 'Ringkasan Harian', icon: <FiBookOpen /> },
    { key: 'orders', label: 'Review Pesanan', icon: <FiEdit3 /> },
    { key: 'settings', label: 'Pengaturan Integrasi', icon: <FiSettings /> },
  ];

  return (
    <Box>
      <HStack justify="space-between" align="flex-start" mb={4} wrap="wrap" gap={4}>
        <Box>
          <Heading>Chat & AI</Heading>
          <Text color="gray.500" fontSize="sm">
            Pantau grup WhatsApp, ringkas percakapan harian, lalu review dan import pesanan dalam satu tempat.
          </Text>
        </Box>
        <Button size="sm" variant="outline" onClick={fetchStatus}>
          <FiRefreshCw /> Refresh Status
        </Button>
      </HStack>

      {/* Setup status checklist */}
      <Card.Root mb={5} bg="gray.50">
        <Card.Body py={3}>
          <Stack gap={3}>
            <Box display={{ base: 'block', md: 'grid' }} gridTemplateColumns={{ md: 'repeat(3, 1fr)' }} gap={3}>
              <Box p={3} borderWidth="1px" borderRadius="md" bg="white">
                <HStack justify="space-between" mb={1}>
                  <Text fontWeight="medium" fontSize="sm">1. Koneksi Wablas & AI</Text>
                  <StepBadge
                    done={status.wablasReady && status.aiReady}
                    label={status.wablasReady && status.aiReady ? 'Siap' : 'Belum lengkap'}
                  />
                </HStack>
                <HStack gap={2} wrap="wrap" mb={2}>
                  <StepBadge done={status.wablasReady} label="Wablas" />
                  <StepBadge done={status.aiReady} label="Gemini" />
                </HStack>
                <Button size="xs" variant="outline" onClick={() => setTab('settings')}>
                  Atur Koneksi
                </Button>
              </Box>

              <Box p={3} borderWidth="1px" borderRadius="md" bg="white">
                <HStack justify="space-between" mb={1}>
                  <Text fontWeight="medium" fontSize="sm">2. Grup & Produk</Text>
                  <StepBadge
                    done={status.activeGroups > 0}
                    label={status.activeGroups > 0 ? `${status.activeGroups} grup aktif` : 'Belum ada grup'}
                  />
                </HStack>
                <Text fontSize="xs" color="gray.500" mb={2}>
                  {status.monitoredProducts > 0
                    ? `${status.monitoredProducts} produk dipantau`
                    : 'Belum ada produk yang dipantau (opsional untuk ringkasan)'}
                </Text>
                <Button size="xs" variant="outline" onClick={() => setTab('settings')}>
                  Kelola Grup & Produk
                </Button>
              </Box>

              <Box p={3} borderWidth="1px" borderRadius="md" bg="white">
                <HStack justify="space-between" mb={1}>
                  <Text fontWeight="medium" fontSize="sm">3. Ringkas & Review</Text>
                  <StepBadge
                    done={status.wablasReady && status.aiReady && status.activeGroups > 0}
                    label={status.wablasReady && status.aiReady && status.activeGroups > 0 ? 'Siap jalan' : 'Selesaikan langkah 1-2'}
                  />
                </HStack>
                <Text fontSize="xs" color="gray.500" mb={2}>
                  Klik Ringkas Sekarang pada tanggal yang diinginkan, lalu review kandidat pesanan.
                </Text>
                <Button size="xs" variant="outline" onClick={() => setTab('summaries')}>
                  Ke Ringkasan Harian
                </Button>
              </Box>
            </Box>
          </Stack>
        </Card.Body>
      </Card.Root>

      {/* Tabs */}
      <HStack gap={2} mb={4} borderBottomWidth="1px" pb={2} wrap="wrap">
        {tabs.map((item) => (
          <Button
            key={item.key}
            size="sm"
            variant={tab === item.key ? 'solid' : 'ghost'}
            colorPalette={tab === item.key ? 'blue' : 'gray'}
            onClick={() => setTab(item.key)}
          >
            {item.icon} {item.label}
          </Button>
        ))}
      </HStack>

      {tab === 'summaries' && (
        <AdminChatSummaries
          embedded
          onReviewCandidate={openReview}
          onSummarized={fetchStatus}
          onGoToSettings={() => setTab('settings')}
        />
      )}

      {tab === 'orders' && (
        <AdminChatOrders
          embedded
          focusCandidateId={focusCandidateId}
          onFocusHandled={() => setFocusCandidateId(null)}
        />
      )}

      {tab === 'settings' && <WablasIntegrationSettings onChanged={fetchStatus} />}
    </Box>
  );
};

export default AdminChatCenter;
