import React, { useEffect, useState } from 'react';
import { Link as RouterLink } from 'react-router-dom';
import {
  Badge,
  Box,
  Button,
  Card,
  HStack,
  Heading,
  Input,
  Link as ChakraLink,
  NativeSelect,
  Stack,
  Text,
} from '@chakra-ui/react';
import { FiRefreshCw, FiPlay, FiEdit3, FiSettings, FiTrash2 } from 'react-icons/fi';
import client from '../../api/client';
import { toaster } from '../../components/ui/toaster';

interface AdminChatSummariesProps {
  embedded?: boolean;
  onReviewCandidate?: (candidateId: number) => void;
  onSummarized?: () => void;
  onGoToSettings?: () => void;
}

const STATUS_COLORS: Record<string, string> = {
  pending: 'gray',
  processing: 'blue',
  completed: 'green',
  failed: 'red',
};

const CANDIDATE_COLORS: Record<string, string> = {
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

const AdminChatSummaries: React.FC<AdminChatSummariesProps> = ({
  embedded = false,
  onReviewCandidate,
  onSummarized,
  onGoToSettings,
}) => {
  const [runs, setRuns] = useState<any[]>([]);
  const [groups, setGroups] = useState<any[]>([]);
  const [loading, setLoading] = useState(true);
  const [summarizing, setSummarizing] = useState(false);
  const [summaryDate, setSummaryDate] = useState(todayString());
  const [dateFrom, setDateFrom] = useState('');
  const [dateTo, setDateTo] = useState('');
  const [groupId, setGroupId] = useState('');

  const fetchSummaries = async () => {
    setLoading(true);
    try {
      const params: Record<string, any> = {};
      if (dateFrom) params.date_from = dateFrom;
      if (dateTo) params.date_to = dateTo;
      if (groupId) params.group_id = groupId;
      const res = await client.get('/admin/chat-summaries', { params });
      setRuns(Array.isArray(res.data?.runs) ? res.data.runs : []);
      setGroups(Array.isArray(res.data?.groups) ? res.data.groups : []);
    } catch (error: any) {
      console.error(error);
      toaster.create({
        title: 'Gagal mengambil ringkasan chat',
        description: error?.response?.data?.message,
        type: 'error',
      });
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    fetchSummaries();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [dateFrom, dateTo, groupId]);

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
      fetchSummaries();
      onSummarized?.();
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

  const handleDeleteRun = async (run: any) => {
    if (!window.confirm('Hapus ringkasan ini? Kandidat yang belum diimport akan ikut terhapus; kandidat yang sudah diimport dipertahankan tanpa ringkasan.')) {
      return;
    }
    try {
      const res = await client.delete(`/admin/chat-summaries/${run.id}`);
      toaster.create({ title: res.data?.message || 'Ringkasan dihapus', type: 'success' });
      fetchSummaries();
      onSummarized?.();
    } catch (error: any) {
      toaster.create({
        title: 'Gagal menghapus ringkasan',
        description: error?.response?.data?.message || 'Terjadi kesalahan',
        type: 'error',
      });
    }
  };

  const handleClearConversation = async (run: any) => {
    if (!window.confirm('Hapus isi ringkasan percakapan umum ini?')) return;
    try {
      const res = await client.delete(`/admin/chat-summaries/${run.id}/conversation-summary`);
      toaster.create({ title: res.data?.message || 'Percakapan umum dihapus', type: 'success' });
      fetchSummaries();
    } catch (error: any) {
      toaster.create({
        title: 'Gagal menghapus percakapan umum',
        description: error?.response?.data?.message || 'Terjadi kesalahan',
        type: 'error',
      });
    }
  };

  const handleDeleteCandidate = async (candidate: any) => {
    if (!window.confirm('Hapus kandidat pesanan ini?')) return;
    try {
      const res = await client.delete(`/admin/wa-order-candidates/${candidate.id}`);
      toaster.create({ title: res.data?.message || 'Kandidat dihapus', type: 'success' });
      fetchSummaries();
      onSummarized?.();
    } catch (error: any) {
      toaster.create({
        title: 'Gagal menghapus kandidat',
        description: error?.response?.data?.message || 'Terjadi kesalahan',
        type: 'error',
      });
    }
  };

  return (
    <Box>
      {!embedded && (
        <HStack justify="space-between" align="flex-start" mb={6} wrap="wrap" gap={4}>
          <Box>
            <Heading>Ringkasan Chat</Heading>
            <Text color="gray.500" fontSize="sm">
              Ringkasan harian seluruh percakapan grup, dipisahkan antara obrolan umum dan pembahasan pesanan.
            </Text>
          </Box>
        </HStack>
      )}

      {/* Action bar */}
      <Card.Root mb={5}>
        <Card.Body>
          <Stack gap={3}>
            <HStack justify="space-between" wrap="wrap" gap={3} align="flex-end">
              <Box>
                <Text fontSize="xs" mb={1} fontWeight="medium">Tanggal yang diringkas</Text>
                <HStack gap={2}>
                  <Input
                    type="date"
                    size="sm"
                    value={summaryDate}
                    onChange={(e) => setSummaryDate(e.target.value)}
                    maxW="170px"
                  />
                  <Button colorPalette="blue" size="sm" onClick={handleSummarize} loading={summarizing}>
                    <FiPlay /> Ringkas Sekarang
                  </Button>
                </HStack>
              </Box>
              <HStack gap={2} wrap="wrap">
                <Button size="sm" variant="outline" onClick={fetchSummaries}>
                  <FiRefreshCw /> Refresh
                </Button>
                {onGoToSettings && (
                  <Button size="sm" variant="ghost" onClick={onGoToSettings}>
                    <FiSettings /> Pengaturan Integrasi
                  </Button>
                )}
              </HStack>
            </HStack>

            <HStack gap={3} wrap="wrap" align="flex-end">
              <Box>
                <Text fontSize="xs" mb={1} fontWeight="medium">Filter Dari Tanggal</Text>
                <Input type="date" size="sm" value={dateFrom} onChange={(e) => setDateFrom(e.target.value)} />
              </Box>
              <Box>
                <Text fontSize="xs" mb={1} fontWeight="medium">Sampai Tanggal</Text>
                <Input type="date" size="sm" value={dateTo} onChange={(e) => setDateTo(e.target.value)} />
              </Box>
              <Box minW="220px">
                <Text fontSize="xs" mb={1} fontWeight="medium">Grup</Text>
                <NativeSelect.Root size="sm">
                  <NativeSelect.Field value={groupId} onChange={(e) => setGroupId(e.target.value)}>
                    <option value="">Semua Grup</option>
                    {groups.map((g: any) => (
                      <option key={g.group_id} value={g.group_id}>{g.name}</option>
                    ))}
                  </NativeSelect.Field>
                </NativeSelect.Root>
              </Box>
            </HStack>
          </Stack>
        </Card.Body>
      </Card.Root>

      {loading ? (
        <Text color="gray.500">Memuat ringkasan...</Text>
      ) : runs.length === 0 ? (
        <Card.Root>
          <Card.Body>
            <Stack gap={2}>
              <Text color="gray.500">
                Belum ada ringkasan chat untuk filter ini. Pilih tanggal lalu klik **Ringkas Sekarang**,
                atau tunggu cron harian berjalan.
              </Text>
              {onGoToSettings && (
                <Box>
                  <Button size="sm" variant="outline" onClick={onGoToSettings}>
                    <FiSettings /> Buka Pengaturan Integrasi
                  </Button>
                </Box>
              )}
            </Stack>
          </Card.Body>
        </Card.Root>
      ) : (
        <Stack gap={5}>
          {runs.map((run) => (
            <Card.Root key={run.id}>
              <Card.Body>
                <Stack gap={2}>
                  <HStack justify="space-between" align="flex-start" wrap="wrap" gap={2}>
                    <HStack gap={2} wrap="wrap">
                      <Heading size="sm">
                        {run.summary_date ? String(run.summary_date).slice(0, 10) : '-'}
                      </Heading>
                      <Badge colorPalette={STATUS_COLORS[run.status] || 'gray'}>{run.status}</Badge>
                      <Badge colorPalette="gray">{run.trigger}</Badge>
                    </HStack>
                    <HStack gap={3} align="center" wrap="wrap">
                      <Text fontSize="xs" color="gray.500">
                        {run.group_name || run.group_id || '-'} • {run.message_count} pesan •{' '}
                        {(run.candidates || []).length} kandidat pesanan
                        {run.ai_model ? ` • ${run.ai_model}` : ''}
                      </Text>
                      <Button
                        size="xs"
                        colorPalette="red"
                        variant="ghost"
                        onClick={() => handleDeleteRun(run)}
                      >
                        <FiTrash2 /> Hapus Ringkasan
                      </Button>
                    </HStack>
                  </HStack>

                  {run.error && (
                    <Text color="red.600" fontSize="sm">Error: {run.error}</Text>
                  )}

                  {Array.isArray(run.topics) && run.topics.length > 0 && (
                    <HStack gap={2} wrap="wrap">
                      {run.topics.map((topic: string, idx: number) => (
                        <Badge key={idx} colorPalette="blue" variant="subtle">{topic}</Badge>
                      ))}
                    </HStack>
                  )}

                  {run.summary && (
                    <Box>
                      <Text fontWeight="semibold" fontSize="sm" mb={1}>Ringkasan Umum</Text>
                      <Text fontSize="sm" whiteSpace="pre-wrap">{run.summary}</Text>
                    </Box>
                  )}

                  <Box
                    display={{ base: 'block', md: 'grid' }}
                    gridTemplateColumns={{ md: '1fr 1fr' }}
                    gap={4}
                    mt={2}
                  >
                    <Box p={3} borderWidth="1px" borderRadius="md" bg="gray.50" mb={{ base: 3, md: 0 }}>
                      <HStack justify="space-between" align="center" mb={2}>
                        <Text fontWeight="semibold" fontSize="sm">Percakapan Umum</Text>
                        {run.conversation_summary && (
                          <Button
                            size="xs"
                            colorPalette="red"
                            variant="ghost"
                            onClick={() => handleClearConversation(run)}
                          >
                            <FiTrash2 /> Hapus
                          </Button>
                        )}
                      </HStack>
                      {run.conversation_summary ? (
                        <Text fontSize="sm" whiteSpace="pre-wrap">{run.conversation_summary}</Text>
                      ) : (
                        <Text fontSize="sm" color="gray.500">Tidak ada catatan obrolan umum.</Text>
                      )}
                    </Box>

                    <Box p={3} borderWidth="1px" borderRadius="md" bg="blue.50">
                      <HStack justify="space-between" mb={2}>
                        <Text fontWeight="semibold" fontSize="sm">Pesanan</Text>
                        {(run.candidates || []).length > 0 && (
                          <Badge colorPalette="blue">{(run.candidates || []).length} kandidat</Badge>
                        )}
                      </HStack>
                      {run.order_summary ? (
                        <Text fontSize="sm" whiteSpace="pre-wrap" mb={2}>{run.order_summary}</Text>
                      ) : null}

                      {(run.candidates || []).length === 0 ? (
                        <Text fontSize="sm" color="gray.500">Tidak ada pembahasan pesanan.</Text>
                      ) : (
                        <Stack gap={2} mt={1}>
                          {run.candidates.map((candidate: any) => (
                            <Box key={candidate.id} p={2} borderWidth="1px" borderRadius="sm" bg="white">
                              <HStack justify="space-between" wrap="wrap" gap={2}>
                                <Text fontSize="sm" fontWeight="medium">
                                  {candidate.checkout_name || '(Tanpa nama)'}
                                  {candidate.phone_number ? ` • ${candidate.phone_number}` : ''}
                                </Text>
                                <HStack gap={2} wrap="wrap">
                                  {candidate.status === 'imported' && (
                                    <Badge colorPalette="teal">Sudah diinput</Badge>
                                  )}
                                  {candidate.duplicate_flag && candidate.duplicate_of_order_id && (
                                    <Badge colorPalette="red">
                                      Sudah ada di pesanan{candidate.matched_order_number ? ` ${candidate.matched_order_number}` : ''}
                                    </Badge>
                                  )}
                                  {!candidate.duplicate_flag &&
                                    candidate.status !== 'imported' &&
                                    candidate.status !== 'superseded' && (
                                      <Badge colorPalette="gray" variant="subtle">Belum diinput</Badge>
                                    )}
                                  <Badge colorPalette={CANDIDATE_COLORS[candidate.status] || 'gray'}>
                                    {candidate.status}
                                  </Badge>
                                </HStack>
                              </HStack>
                              <Text fontSize="xs" color="gray.600" mt={1}>
                                {(candidate.items || []).map((item: any) => (
                                  `${item.quantity}x ${item.product?.name || item.matched_name || '(produk belum dipilih)'} → ${item.recipient_name || '-'}`
                                )).join('; ') || 'Tanpa item'}
                              </Text>
                              {candidate.duplicate_flag && candidate.duplicate_reason && (
                                <Text fontSize="xs" color="red.600" mt={1}>{candidate.duplicate_reason}</Text>
                              )}
                              {candidate.duplicate_of_order_id && (
                                <ChakraLink asChild fontSize="xs" color="red.600" textDecoration="underline">
                                  <RouterLink to={`/admin/orders/${candidate.duplicate_of_order_id}`}>
                                    Lihat pesanan {candidate.matched_order_number || `#${candidate.duplicate_of_order_id}`}
                                  </RouterLink>
                                </ChakraLink>
                              )}
                              <HStack mt={2} gap={2} wrap="wrap">
                                {onReviewCandidate && candidate.status !== 'imported' && (
                                  <Button
                                    size="xs"
                                    colorPalette="blue"
                                    variant="outline"
                                    onClick={() => onReviewCandidate(candidate.id)}
                                  >
                                    <FiEdit3 /> Review / Edit
                                  </Button>
                                )}
                                {candidate.importedOrder && (
                                  <ChakraLink asChild fontSize="xs" color="blue.600" textDecoration="underline">
                                    <RouterLink to={`/admin/orders/${candidate.imported_order_id}`}>
                                      Order {candidate.importedOrder.order_number}
                                    </RouterLink>
                                  </ChakraLink>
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
                            </Box>
                          ))}
                        </Stack>
                      )}
                    </Box>
                  </Box>
                </Stack>
              </Card.Body>
            </Card.Root>
          ))}
        </Stack>
      )}
    </Box>
  );
};

export default AdminChatSummaries;
