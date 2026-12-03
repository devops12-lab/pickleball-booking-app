<?php

namespace App\Services\DatabaseBackup;

use App\Enums\BackupStatus;
use App\Enums\BackupType;
use App\Enums\DatabaseBackupAction;
use App\Models\DatabaseBackup;
use App\Services\DatabaseBackupAuditService;
use App\Services\DatabaseBackupStorageService;
use App\Services\Telegram\TelegramBotClient;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Compresses completed SQL dumps to .sql.gz (splitting parts above Telegram's
 * upload cap) and archives them to the configured Telegram storage chat/channel.
 */
class TelegramBackupStorageService
{
    private const CHUNK_BYTES = 1048576;

    public function __construct(
        protected TelegramBotClient $telegram,
        protected DatabaseBackupStorageService $storage,
        protected DatabaseBackupAuditService $audit,
    ) {}

    public function isConfigured(): bool
    {
        if (! (bool) config('database-backup.telegram.enabled', false)) {
            return false;
        }

        $chatId = trim((string) config('database-backup.telegram.chat_id', ''));

        return $this->telegram->isConfigured() && $chatId !== '';
    }

    /**
     * Compress and upload a completed backup record to Telegram storage.
     *
     * @return array<string, mixed>
     */
    public function upload(DatabaseBackup $backup): array
    {
        if (! $this->isConfigured()) {
            throw new BackupException('Telegram backup storage is disabled or missing bot token / chat ID.');
        }

        if ($backup->status !== BackupStatus::Completed) {
            throw new BackupException('Only completed backups can be uploaded to Telegram.');
        }

        if (! $this->storage->exists($backup->storage_path)) {
            throw new BackupException('The backup file is missing from local storage and cannot be uploaded to Telegram.');
        }

        $chatId = trim((string) config('database-backup.telegram.chat_id', ''));
        $topicId = $this->resolveTopicId($backup->backup_type);
        $copy = $this->storage->localCopy($backup->storage_path, $backup->filename);
        $temporaryFiles = [];

        if ($copy['cleanup']) {
            $temporaryFiles[] = $copy['path'];
        }

        try {
            $gzipFilename = $backup->filename.'.gz';
            $gzipPath = $this->temporaryArtifactPath($backup, $gzipFilename);
            $temporaryFiles[] = $gzipPath;

            $compressedSize = $this->compressFile($copy['path'], $gzipPath);
            $maxPartBytes = max(1024, (int) config('database-backup.telegram.max_part_bytes', 45 * 1024 * 1024));

            if ($compressedSize <= $maxPartBytes) {
                $partsToUpload = [
                    ['part' => 1, 'path' => $gzipPath, 'filename' => $gzipFilename, 'size' => $compressedSize],
                ];
            } else {
                $partsToUpload = $this->splitFile($backup, $gzipPath, $gzipFilename, $maxPartBytes);

                foreach ($partsToUpload as $part) {
                    $temporaryFiles[] = $part['path'];
                }
            }

            $totalParts = count($partsToUpload);
            $uploadedParts = [];
            $options = $topicId !== null ? ['message_thread_id' => $topicId] : [];

            foreach ($partsToUpload as $part) {
                $caption = $this->buildCaption(
                    backup: $backup,
                    compressedSize: $compressedSize,
                    partNumber: $part['part'],
                    totalParts: $totalParts,
                );

                $response = $this->telegram->sendDocument(
                    chatId: $chatId,
                    filePath: $part['path'],
                    filename: $part['filename'],
                    caption: $caption,
                    options: $options,
                );

                $uploadedParts[] = [
                    'part' => $part['part'],
                    'filename' => $part['filename'],
                    'size' => $part['size'],
                    'message_id' => $response['message_id'] ?? null,
                    'file_id' => data_get($response, 'document.file_id'),
                    'file_unique_id' => data_get($response, 'document.file_unique_id'),
                ];
            }

            $archiveMeta = [
                'status' => 'uploaded',
                'chat_id' => $chatId,
                'topic_id' => $topicId,
                'uploaded_at' => CarbonImmutable::now()->toIso8601String(),
                'archive_filename' => $gzipFilename,
                'compressed_size' => $compressedSize,
                'parts_count' => $totalParts,
                'parts' => $uploadedParts,
            ];

            $backup->forceFill([
                'metadata' => array_merge((array) $backup->metadata, [
                    'telegram' => $archiveMeta,
                ]),
            ])->save();

            $this->audit->record(
                action: DatabaseBackupAction::TelegramUploaded,
                backup: $backup,
                metadata: [
                    'filename' => $gzipFilename,
                    'chat_id' => $chatId,
                    'compressed_size' => $compressedSize,
                    'parts_count' => $totalParts,
                    'first_message_id' => $uploadedParts[0]['message_id'] ?? null,
                ],
            );

            $this->notifyRequesterIfDifferentChat($backup, $chatId, $compressedSize, $totalParts);

            return $archiveMeta;
        } finally {
            foreach ($temporaryFiles as $tempFile) {
                if (is_file($tempFile)) {
                    @unlink($tempFile);
                }
            }
        }
    }

    /**
     * Send a safe failure alert to Telegram without throwing.
     */
    public function notifyFailure(DatabaseBackup $backup, string $errorMessage): void
    {
        if (! $this->isConfigured() || ! (bool) config('database-backup.telegram.notify_on_failure', true)) {
            return;
        }

        $chatId = trim((string) config('database-backup.telegram.chat_id', ''));
        $topicId = $this->resolveTopicId($backup->backup_type);
        $timezone = (string) config('database-backup.timezone', 'Asia/Manila');
        $timestamp = CarbonImmutable::now($timezone)->format('Y-m-d H:i:s T');

        $text = implode("\n", [
            '❌ <b>CourtFlex Database Backup Failed</b>',
            '• <b>Type:</b> '.TelegramBotClient::escapeHtml(strtoupper($backup->backup_type->value)),
            '• <b>Database:</b> <code>'.TelegramBotClient::escapeHtml($backup->database_name).'</code> ('.TelegramBotClient::escapeHtml($backup->database_driver).')',
            '• <b>Time:</b> '.TelegramBotClient::escapeHtml($timestamp),
            '• <b>Operation:</b> <code>'.TelegramBotClient::escapeHtml($backup->uuid).'</code>',
            '• <b>Error:</b> '.TelegramBotClient::escapeHtml(mb_substr($errorMessage, 0, 500)),
        ]);

        try {
            $options = $topicId !== null ? ['message_thread_id' => $topicId] : [];
            $this->telegram->sendMessage($chatId, $text, $options);

            $replyChatId = data_get($backup->metadata, 'telegram_reply_chat_id');

            if (is_string($replyChatId) && $replyChatId !== '' && $replyChatId !== $chatId) {
                $this->telegram->sendMessage($replyChatId, $text);
            }
        } catch (Throwable) {
            // Telegram notifications must never disrupt backup error recording.
        }
    }

    /**
     * Format bytes into a concise human-readable string.
     */
    public static function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return "{$bytes} B";
        }

        $units = ['KB', 'MB', 'GB', 'TB'];
        $value = $bytes / 1024;

        foreach ($units as $unit) {
            if ($value < 1024 || $unit === 'TB') {
                return number_format($value, 2)." {$unit}";
            }

            $value /= 1024;
        }

        return number_format($value, 2).' TB';
    }

    private function compressFile(string $sourcePath, string $destinationPath): int
    {
        $level = max(1, min(9, (int) config('database-backup.telegram.compression_level', 6)));
        $source = @fopen($sourcePath, 'rb');
        $destination = @gzopen($destinationPath, "wb{$level}");

        if ($source === false || $destination === false) {
            if (is_resource($source)) {
                fclose($source);
            }

            if ($destination !== false) {
                gzclose($destination);
            }

            throw new BackupException('Unable to compress the database backup for Telegram upload.');
        }

        try {
            while (! feof($source)) {
                $chunk = fread($source, self::CHUNK_BYTES);

                if ($chunk === false) {
                    throw new BackupException('Failed reading backup file while compressing for Telegram.');
                }

                if ($chunk !== '' && gzwrite($destination, $chunk) === false) {
                    throw new BackupException('Failed writing gzip archive for Telegram upload.');
                }
            }
        } finally {
            fclose($source);
            gzclose($destination);
        }

        clearstatcache(true, $destinationPath);

        if (! is_file($destinationPath)) {
            throw new BackupException('The compressed backup archive could not be created.');
        }

        return (int) filesize($destinationPath);
    }

    /**
     * @return list<array{part: int, path: string, filename: string, size: int}>
     */
    private function splitFile(
        DatabaseBackup $backup,
        string $gzipPath,
        string $gzipFilename,
        int $maxPartBytes,
    ): array {
        $source = @fopen($gzipPath, 'rb');

        if ($source === false) {
            throw new BackupException('Unable to open compressed archive for multi-part Telegram splitting.');
        }

        $parts = [];
        $partIndex = 1;

        try {
            while (! feof($source)) {
                $partFilename = sprintf('%s.part%03d', $gzipFilename, $partIndex);
                $partPath = $this->temporaryArtifactPath($backup, $partFilename);
                $target = @fopen($partPath, 'wb');

                if ($target === false) {
                    throw new BackupException("Unable to create archive split part {$partFilename}.");
                }

                $written = 0;

                try {
                    while ($written < $maxPartBytes && ! feof($source)) {
                        $toRead = min(self::CHUNK_BYTES, $maxPartBytes - $written);
                        $chunk = fread($source, $toRead);

                        if ($chunk === false) {
                            throw new BackupException('Failed reading compressed archive while splitting parts.');
                        }

                        if ($chunk === '') {
                            break;
                        }

                        $bytes = fwrite($target, $chunk);

                        if ($bytes === false) {
                            throw new BackupException('Failed writing split backup part for Telegram.');
                        }

                        $written += $bytes;
                    }
                } finally {
                    fclose($target);
                }

                if ($written === 0) {
                    @unlink($partPath);

                    break;
                }

                $parts[] = [
                    'part' => $partIndex,
                    'path' => $partPath,
                    'filename' => $partFilename,
                    'size' => $written,
                ];

                $partIndex++;
            }
        } finally {
            fclose($source);
        }

        return $parts;
    }

    private function temporaryArtifactPath(DatabaseBackup $backup, string $artifactFilename): string
    {
        $directory = storage_path('app/'.trim((string) config('database-backup.temporary_path', 'database-backups-tmp'), '/'));

        if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new BackupException('The temporary backup directory could not be created.');
        }

        $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', $artifactFilename) ?: 'backup.sql.gz';

        return $directory.DIRECTORY_SEPARATOR."tg_{$backup->id}_{$safeName}";
    }

    private function resolveTopicId(BackupType $type): ?int
    {
        $topic = config("database-backup.telegram.topic_ids.{$type->value}");

        if ($topic === null || $topic === '') {
            return null;
        }

        return ctype_digit((string) $topic) ? (int) $topic : null;
    }

    private function buildCaption(
        DatabaseBackup $backup,
        int $compressedSize,
        int $partNumber,
        int $totalParts,
    ): string {
        $timezone = (string) config('database-backup.timezone', 'Asia/Manila');
        $completedAt = ($backup->completed_at ?? CarbonImmutable::now())
            ->setTimezone($timezone)
            ->format('Y-m-d H:i:s T');

        $typeBadge = strtoupper($backup->backup_type->value);
        $header = $totalParts > 1
            ? "🗄 <b>CourtFlex {$typeBadge} Backup [Part {$partNumber}/{$totalParts}]</b>"
            : "🗄 <b>CourtFlex {$typeBadge} Backup</b>";

        $lines = [
            $header,
            '• <b>Database:</b> <code>'.TelegramBotClient::escapeHtml($backup->database_name).'</code> ('.TelegramBotClient::escapeHtml($backup->database_driver).')',
            '• <b>SQL Size:</b> '.self::formatBytes((int) $backup->file_size).' → <b>Gzip:</b> '.self::formatBytes($compressedSize),
            '• <b>Completed:</b> '.TelegramBotClient::escapeHtml($completedAt),
            '• <b>UUID:</b> <code>'.TelegramBotClient::escapeHtml($backup->uuid).'</code>',
        ];

        if ($backup->checksum_sha256 !== null) {
            $lines[] = '• <b>SHA-256:</b> <code>'.TelegramBotClient::escapeHtml(substr($backup->checksum_sha256, 0, 16)).'…</code>';
        }

        if ($totalParts > 1 && $partNumber === $totalParts) {
            $lines[] = '• <b>Reassemble:</b> <code>cat '.TelegramBotClient::escapeHtml($backup->filename).'.gz.part* &gt; backup.sql.gz &amp;&amp; gunzip backup.sql.gz</code>';
        }

        return mb_substr(implode("\n", $lines), 0, 1024);
    }

    private function notifyRequesterIfDifferentChat(
        DatabaseBackup $backup,
        string $storageChatId,
        int $compressedSize,
        int $totalParts,
    ): void {
        $replyChatId = data_get($backup->metadata, 'telegram_reply_chat_id');

        if (! is_string($replyChatId) || $replyChatId === '' || $replyChatId === $storageChatId) {
            return;
        }

        $partsNote = $totalParts > 1 ? " ({$totalParts} parts)" : '';
        $text = implode("\n", [
            '✅ <b>Backup Completed &amp; Archived to Telegram</b>',
            '• <b>Type:</b> '.TelegramBotClient::escapeHtml(strtoupper($backup->backup_type->value)),
            '• <b>File:</b> <code>'.TelegramBotClient::escapeHtml($backup->filename.'.gz').'</code>'.$partsNote,
            '• <b>Size:</b> '.self::formatBytes((int) $backup->file_size).' → '.self::formatBytes($compressedSize),
            '• <b>UUID:</b> <code>'.TelegramBotClient::escapeHtml($backup->uuid).'</code>',
        ]);

        try {
            $this->telegram->sendMessage($replyChatId, $text);
        } catch (Throwable) {
            // Archive upload already succeeded; do not fail the job on reply error.
        }
    }
}
