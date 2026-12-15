<?php

namespace App\Console\Commands;

use App\Models\WaMessage;
use App\Models\WaMonitoredGroup;
use App\Services\ChatOrderSummarizer;
use App\Services\IntegrationSettingsService;
use Carbon\Carbon;
use Illuminate\Console\Command;

class SummarizeWablasCommand extends Command
{
    protected $signature = 'wablas:summarize
                            {--date= : Tanggal ringkasan (YYYY-MM-DD), default hari ini}
                            {--group= : Group ID tertentu (default semua grup aktif)}
                            {--force : Jalankan ulang walau sudah ada hasil}
                            {--scheduled : Mode dipanggil scheduler (cek jam dari setting)}';

    protected $description = 'Ringkas chat grup Wablas harian menjadi kandidat pesanan';

    public function handle(ChatOrderSummarizer $summarizer, IntegrationSettingsService $settings): int
    {
        @set_time_limit(0);

        $allSettings = $settings->all();
        $tz = $allSettings['ai_timezone'] ?: 'Asia/Jakarta';
        $now = Carbon::now($tz);

        if ($this->option('scheduled')) {
            $scheduleTime = (string) ($allSettings['ai_schedule_time'] ?? '23:55');
            if ($now->format('H:i') !== $scheduleTime) {
                return self::SUCCESS;
            }
        }

        $dateString = $this->option('date') ?: $now->toDateString();
        try {
            $date = Carbon::parse($dateString);
        } catch (\Throwable) {
            $this->error("Format tanggal tidak valid: {$dateString}");

            return self::FAILURE;
        }

        $groupOption = $this->option('group');
        if ($groupOption) {
            $groupIds = [(string) $groupOption];
        } else {
            $groupIds = WaMonitoredGroup::where('is_active', true)->pluck('group_id')->all();
        }

        if (empty($groupIds)) {
            $this->info('Tidak ada grup aktif untuk diringkas.');

            return self::SUCCESS;
        }

        $force = (bool) $this->option('force');
        $trigger = $this->option('scheduled') ? 'schedule' : 'manual';
        $exit = self::SUCCESS;

        foreach ($groupIds as $groupId) {
            try {
                $run = $summarizer->summarize($groupId, $date, $trigger, $force);
                $this->info(sprintf(
                    'Grup %s tanggal %s: run #%d status %s (%d pesan, %d kandidat)',
                    $groupId,
                    $date->toDateString(),
                    $run->id,
                    $run->status,
                    $run->message_count,
                    $run->candidates()->count()
                ));
                if ($run->status === 'failed') {
                    $this->error('  Error: ' . $run->error);
                    $exit = self::FAILURE;
                }
            } catch (\Throwable $e) {
                $this->error("Grup {$groupId} gagal: {$e->getMessage()}");
                $exit = self::FAILURE;
            }
        }

        if ($this->option('scheduled')) {
            $retentionDays = max(1, (int) ($allSettings['message_retention_days'] ?? 60));
            WaMessage::where('created_at', '<', now()->subDays($retentionDays))->delete();
        }

        return $exit;
    }
}
