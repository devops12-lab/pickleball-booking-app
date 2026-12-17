<?php

namespace App\Http\Controllers\Api\V1\Sysadmin;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Services\AuditLogService;
use App\Services\Sysadmin\SystemConfigService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class SystemConfigController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly SystemConfigService $config,
        private readonly AuditLogService $auditLogs,
    ) {}

    public function show(): JsonResponse
    {
        return $this->successResponse(
            data: $this->config->inspect(),
            message: 'System configuration retrieved.'
        );
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            // 1. General, Security & Docs
            'app_name' => ['sometimes', 'string', 'min:2', 'max:100'],
            'app_url' => ['sometimes', 'url', 'max:255'],
            'frontend_url' => ['sometimes', 'url', 'max:255'],
            'app_timezone' => ['sometimes', 'timezone'],
            'trusted_proxies' => ['sometimes', 'nullable', 'string', 'max:255'],
            'api_docs_enabled' => ['sometimes', 'boolean'],
            'data_model_docs_enabled' => ['sometimes', 'boolean'],
            'workflow_docs_enabled' => ['sometimes', 'boolean'],
            'google_auth_enabled' => ['sometimes', 'boolean'],
            'maintenance_mode' => ['sometimes', 'boolean'],

            // 2. CORS, Sanctum & Sessions
            'frontend_allowed_origins' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'sanctum_stateful_domains' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'sanctum_expiration' => ['sometimes', 'integer', 'min:5', 'max:525600'],
            'cors_supports_credentials' => ['sometimes', 'boolean'],
            'cors_max_age' => ['sometimes', 'integer', 'min:0', 'max:86400'],
            'session_lifetime' => ['sometimes', 'integer', 'min:5', 'max:43200'],
            'session_domain' => ['sometimes', 'nullable', 'string', 'max:255'],
            'session_secure_cookie' => ['sometimes', 'boolean'],
            'session_encrypt' => ['sometimes', 'boolean'],
            'session_same_site' => ['sometimes', 'in:lax,strict,none'],

            // 3. Database Backups & Weekly Reports
            'backup_enabled' => ['sometimes', 'boolean'],
            'backup_execute_synchronously' => ['sometimes', 'boolean'],
            'backup_timezone' => ['sometimes', 'timezone'],
            'backup_max_upload_size' => ['sometimes', 'integer', 'min:1024', 'max:524288'],
            'backup_restore_enabled' => ['sometimes', 'boolean'],
            'backup_restore_safety_backup' => ['sometimes', 'boolean'],
            'backup_restore_require_safety_backup' => ['sometimes', 'boolean'],
            'backup_restore_maintenance_mode' => ['sometimes', 'boolean'],
            'backup_notification_email' => [
                'sometimes',
                'nullable',
                'string',
                'max:1000',
                static function (string $attribute, mixed $value, \Closure $fail): void {
                    if ($value === null || trim((string) $value) === '') {
                        return;
                    }

                    foreach (array_map('trim', explode(',', (string) $value)) as $email) {
                        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                            $fail('Enter one or more valid email addresses separated by commas.');

                            return;
                        }
                    }
                },
            ],
            'backup_weekly_report_enabled' => ['sometimes', 'boolean'],
            'backup_weekly_report_day' => ['sometimes', 'integer', 'min:0', 'max:6'],
            'backup_weekly_report_time' => ['sometimes', 'regex:/^\d{2}:\d{2}$/'],

            // 4. Telegram Backup Bot
            'telegram_backup_enabled' => ['sometimes', 'boolean'],
            'telegram_backup_auto_upload' => ['sometimes', 'boolean'],
            'telegram_backup_notify_on_failure' => ['sometimes', 'boolean'],
            'telegram_backup_chat_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'telegram_backup_allowed_user_ids' => ['sometimes', 'nullable', 'string', 'max:500'],
            'telegram_backup_allowed_chat_ids' => ['sometimes', 'nullable', 'string', 'max:500'],
            'telegram_backup_bot_token' => ['sometimes', 'nullable', 'string', 'max:255'],
            'telegram_backup_webhook_secret' => ['sometimes', 'nullable', 'string', 'max:255'],

            // 5. Mail & SMTP Failover
            'mail_default' => ['sometimes', 'in:failover,smtp,log,array'],
            'mail_from_address' => ['sometimes', 'email', 'max:255'],
            'mail_from_name' => ['sometimes', 'string', 'max:120'],
            'mail_failover_order' => ['sometimes', 'string', 'max:120'],
            'mailtrap_host' => ['sometimes', 'nullable', 'string', 'max:255'],
            'mailtrap_port' => ['sometimes', 'integer', 'min:1', 'max:65535'],
            'mailtrap_username' => ['sometimes', 'nullable', 'string', 'max:255'],
            'mailtrap_password' => ['sometimes', 'nullable', 'string', 'max:255'],
            'mailjet_host' => ['sometimes', 'nullable', 'string', 'max:255'],
            'mailjet_port' => ['sometimes', 'integer', 'min:1', 'max:65535'],
            'mailjet_username' => ['sometimes', 'nullable', 'string', 'max:255'],
            'mailjet_password' => ['sometimes', 'nullable', 'string', 'max:255'],
            'mail_failover_health_enabled' => ['sometimes', 'boolean'],
            'mail_failover_failure_threshold' => ['sometimes', 'integer', 'min:1', 'max:20'],
            'mail_failover_cooldown_seconds' => ['sometimes', 'integer', 'min:10', 'max:86400'],

            // 6. Storage & Audit Retention
            'uploads_disk' => ['sometimes', 'in:public,s3,r2'],
            'audit_log_prune_enabled' => ['sometimes', 'boolean'],
            'audit_log_retention_days' => ['sometimes', 'integer', 'min:7', 'max:3650'],

            // 7. Offline-First PWA Sync & Functional Brackets
            'sync_enabled' => ['sometimes', 'boolean'],
            'sync_tracking_enabled' => ['sometimes', 'boolean'],
            'sync_min_client_version' => ['sometimes', 'string', 'min:1', 'max:32'],
            'sync_max_push_batch' => ['sometimes', 'integer', 'min:1', 'max:250'],
            'sync_pull_limit' => ['sometimes', 'integer', 'min:10', 'max:500'],
            'sync_max_pull_limit' => ['sometimes', 'integer', 'min:10', 'max:1000', 'gte:sync_pull_limit'],
            'brackets_enabled' => ['sometimes', 'boolean'],
        ]);

        $snapshot = $this->config->updateOverrides($validated);

        $this->auditLogs->log(
            action: 'sysadmin.config.updated',
            user: $request->user(),
            newValues: $this->config->redactForAudit($validated),
        );

        return $this->successResponse(
            data: $snapshot,
            message: 'System configuration saved and applied.'
        );
    }

    public function reset(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'section' => ['sometimes', 'nullable', 'in:general,cors_session,backups,telegram,mail,storage_audit,sync_brackets'],
        ]);

        $section = $validated['section'] ?? null;
        $deleted = $this->config->resetOverrides($section);

        $this->auditLogs->log(
            action: 'sysadmin.config.reset',
            user: $request->user(),
            newValues: ['section' => $section ?? 'all', 'removed_overrides' => $deleted],
        );

        return $this->successResponse(
            data: [
                'section' => $section ?? 'all',
                'removed_overrides' => $deleted,
                'snapshot' => $this->config->inspect(),
            ],
            message: 'Configuration overrides reset to '.$this->config->activeEnvFilename().' defaults.'
        );
    }

    public function sendTestEmail(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'recipient' => ['required', 'email', 'max:255'],
        ]);

        try {
            $appName = (string) config('app.name', 'CourtFlex');
            Mail::raw(
                "This is a test email from the {$appName} System Administrator Panel (".now()->toDateTimeString().').',
                static function ($message) use ($validated, $appName): void {
                    $message->to($validated['recipient'])
                        ->subject("[{$appName}] SysAdmin SMTP Configuration Test");
                }
            );
        } catch (Throwable $exception) {
            return $this->errorResponse(
                message: 'Failed to send test email: '.$exception->getMessage(),
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $this->auditLogs->log(
            action: 'sysadmin.config.test_email_sent',
            user: $request->user(),
            newValues: ['recipient' => $validated['recipient']],
        );

        return $this->successResponse(
            data: ['recipient' => $validated['recipient'], 'mailer' => (string) config('mail.default')],
            message: "Test email sent to {$validated['recipient']}."
        );
    }

    public function envDockerTemplate(): JsonResponse
    {
        $filename = $this->config->activeEnvFilename();

        return $this->successResponse(
            data: [
                'filename' => $filename,
                'content' => $this->config->exportSanitizedEnvDocker(),
            ],
            message: "Sanitized {$filename} template generated."
        );
    }
}
