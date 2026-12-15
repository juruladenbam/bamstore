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
import { FiRefreshCw, FiEdit3 } from 'react-icons/fi';
import client from '../../api/client';
import { toaster } from '../../components/ui/toaster';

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

const AdminChatSummaries: React.FC = () => {
  const [runs, setRuns] = useState<any[]>([]);
  const [groups, setGroups] = useState<any[]>([]);
  const [loading, setLoading] = useState(true);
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

  return (
    <Box>
      <HStack justify="space-between" align="flex-start" mb={6} wrap="wrap" gap={4}>
        <Box>
          <Heading>Ringkasan Chat</Heading>
          <Text color="gray.500" fontSize="sm">
            Ringkasan harian seluruh percakapan grup, dipisahkan antara obrolan umum dan pembahasan pesanan.
          </Text>
        </Box>
        <HStack gap={2} wrap="wrap">
          <Button variant="outline" onClick={fetchSummaries}>
            <FiRefreshCw /> Refresh
          </Button>
          <Button asChild colorPalette="blue" variant="outline">
            <RouterLink to="/admin/chat-orders">
              <FiEdit3 /> Pesanan Chat
            </RouterLink>
          </Button>
        </HStack>
      </HStack>

      <HStack gap={3} mb={4} wrap="wrap" align="flex-end">
        <Box>
          <Text fontSize="xs" mb={1} fontWeight="medium">Dari Tanggal</Text>
          <Input type="date" size="sm" value={dateFrom} onChange={(e) => setDateFrom(e.target.value)} />
        </Box>
        <Box>
          <Text fontSize="xs" mb={1} fontWeight="medium">Sampai Tanggal</Text>
          <Input type="date" size="sm" value={dateTo} onChange={(e) => setDateTo(e.target.value)} />
        </Box>
        <Box minW="240px">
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

      {loading ? (
        <Text color="gray.500">Memuat ringkasan...</Text>
      ) : runs.length === 0 ? (
        <Card.Root>
          <Card.Body>
            <Text color="gray.500">
              Belum ada ringkasan chat. Jalankan ringkasan dari halaman Pesanan Chat atau tunggu cron harian.
            </Text>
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
                    <Text fontSize="xs" color="gray.500">
                      {run.group_name || run.group_id || '-'} • {run.message_count} pesan •{' '}
                      {(run.candidates || []).length} kandidat pesanan
                      {run.ai_model ? ` • ${run.ai_model}` : ''}
                    </Text>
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
                      <Text fontWeight="semibold" fontSize="sm" mb={2}>Percakapan Umum</Text>
                      {run.conversation_summary ? (
                        <Text fontSize="sm" whiteSpace="pre-wrap">{run.conversation_summary}</Text>
                      ) : (
                        <Text fontSize="sm" color="gray.500">Tidak ada catatan obrolan umum.</Text>
                      )}
                    </Box>

                    <Box p={3} borderWidth="1px" borderRadius="md" bg="blue.50">
                      <Text fontWeight="semibold" fontSize="sm" mb={2}>Pesanan</Text>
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
                                <Badge colorPalette={CANDIDATE_COLORS[candidate.status] || 'gray'}>
                                  {candidate.status}
                                </Badge>
                              </HStack>
                              <Text fontSize="xs" color="gray.600" mt={1}>
                                {(candidate.items || []).map((item: any) => (
                                  `${item.quantity}x ${item.product?.name || item.matched_name || '(produk belum dipilih)'} → ${item.recipient_name || '-'}`
                                )).join('; ') || 'Tanpa item'}
                              </Text>
                              {candidate.importedOrder && (
                                <ChakraLink asChild fontSize="xs" color="blue.600" textDecoration="underline">
                                  <RouterLink to={`/admin/orders/${candidate.imported_order_id}`}>
                                    Order {candidate.importedOrder.order_number}
                                  </RouterLink>
                                </ChakraLink>
                              )}
                            </Box>
                          ))}
                        </Stack>
                      )}

                      {(run.candidates || []).length > 0 && (
                        <Button asChild size="xs" variant="outline" mt={3}>
                          <RouterLink to="/admin/chat-orders">
                            Review di Pesanan Chat
                          </RouterLink>
                        </Button>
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
