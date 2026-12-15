<?php

namespace App\Services;

use App\Models\ConversationMessage;
use App\Models\ConversationThread;
use App\Models\PatientDevice;
use App\Models\PatientDeviceSubscription;
use App\Models\PatientPrincipal;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class PatientMessagingService
{
    public const PUSH_OPT_IN_VERSION = 'patient-message-push-v1';

    public function __construct(
        private readonly PatientSelfService $patients,
        private readonly MessagingService $messaging,
        private readonly PatientAuthAuditService $audit,
    ) {}

    public function threads(PatientPrincipal $principal, int $tenantId, string $patientRef, array $input): LengthAwarePaginator
    {
        [$link, $patient] = $this->patients->resolve($principal, $tenantId, $patientRef);
        $filters = Validator::make($input, [
            'page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ])->validate();
        $page = ConversationThread::query()->with(['state', 'participants' => fn ($query) => $query->active()])
            ->where('tenant_id', $tenantId)->where('patient_id', $patient->id)
            ->whereHas('participants', fn ($query) => $query->active()->whereNull('user_id')->where('patient_id', $patient->id))
            ->orderByDesc('id')->paginate($filters['per_page'] ?? 20);
        $page->setCollection($page->getCollection()->map(fn (ConversationThread $thread) => $this->threadSummary($thread)));
        $this->audit->record('patient.conversations.viewed', 'allowed', $principal->id, $tenantId, metadata: ['link_id' => $link->public_id]);

        return $page;
    }

    public function thread(PatientPrincipal $principal, int $tenantId, string $patientRef, int $threadId): array
    {
        [$link, $patient] = $this->patients->resolve($principal, $tenantId, $patientRef);
        $thread = $this->patientThread($tenantId, $patient->id, $threadId);
        $this->audit->record('patient.conversation.viewed', 'allowed', $principal->id, $tenantId, metadata: ['link_id' => $link->public_id]);

        return $this->threadSummary($thread);
    }

    public function messages(PatientPrincipal $principal, int $tenantId, string $patientRef, int $threadId, array $input): LengthAwarePaginator
    {
        [$link, $patient] = $this->patients->resolve($principal, $tenantId, $patientRef);
        $data = Validator::make($input, ['page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'between:1,100']])->validate();
        $thread = $this->patientThread($tenantId, $patient->id, $threadId);
        $page = $thread->messages()->orderBy('id')->paginate($data['per_page'] ?? 50);
        $page->setCollection($page->getCollection()->map(fn (ConversationMessage $message) => $this->patientMessage($message)));
        $this->audit->record('patient.conversation_history.viewed', 'allowed', $principal->id, $tenantId, metadata: ['link_id' => $link->public_id]);

        return $page;
    }

    public function send(PatientPrincipal $principal, int $tenantId, string $patientRef, int $threadId, array $input): array
    {
        $this->only($input, ['body', 'idempotency_key']);
        $data = Validator::make($input, [
            'body' => ['required', 'string', 'min:1', 'max:10000', 'regex:/\S/u'],
            'idempotency_key' => ['required', 'string', 'max:100', 'regex:/\A[A-Za-z0-9._:-]+\z/'],
        ])->validate();

        return DB::transaction(function () use ($principal, $tenantId, $patientRef, $threadId, $data): array {
            $this->messaging->lockTenant();
            [$link, $patient] = $this->patients->resolve($principal, $tenantId, $patientRef, true);
            $thread = $this->patientThread($tenantId, $patient->id, $threadId, true);
            abort_if(app(CommunicationGovernanceService::class)->state($thread)->status === 'archived', 409);
            $staff = $thread->participants()->active()->whereNotNull('user_id')->get();
            abort_if($staff->isEmpty(), 409, 'No clinic recipient is currently available.');
            foreach ($staff as $participant) {
                $user = User::forCurrentTenant()->find($participant->user_id);
                abort_unless($user && $this->messaging->permitted($user, 'patient_view'), 403);
            }
            abort_unless($staff->contains(fn ($participant) => ($user = User::forCurrentTenant()->find($participant->user_id))
                && $this->messaging->permitted($user, 'patient_send')), 403);

            $hash = hash('sha256', json_encode([$thread->id, $data['idempotency_key'], $data['body'], 'message'], JSON_THROW_ON_ERROR));
            $existing = ConversationMessage::query()->where('tenant_id', $tenantId)->where('sender_principal_id', $principal->id)
                ->where('idempotency_key', $data['idempotency_key'])->first();
            if ($existing !== null) {
                abort_unless(hash_equals($existing->payload_hash, $hash), 409, 'Idempotency key already used for another message.');

                return ['message' => $this->patientMessage($existing), 'created' => false];
            }
            abort_if(ConversationMessage::query()->where('tenant_id', $tenantId)->where('sender_principal_id', $principal->id)
                ->where('created_at', '>=', now('UTC')->subMinute())->count() >= 20, 429);
            abort_if(ConversationMessage::query()->where('tenant_id', $tenantId)
                ->whereIn('thread_id', ConversationThread::query()->where('tenant_id', $tenantId)->where('patient_id', $patient->id)->select('id'))
                ->where('created_at', '>=', now('UTC')->subHour())->count() >= 50, 429);

            $patientParticipant = $thread->participants()->active()->where('patient_id', $patient->id)->firstOrFail();
            $recipientIds = $staff->pluck('id')->all();
            $message = ConversationMessage::create([
                'thread_id' => $thread->id, 'sender_id' => $patientParticipant->id, 'actor_id' => null,
                'sender_principal_id' => $principal->id, 'sender_principal_link_id' => $link->id,
                'recipient_ids' => $recipientIds, 'body' => trim($data['body']), 'kind' => 'message',
                'channel' => 'in_app', 'delivery_state' => 'available', 'idempotency_key' => $data['idempotency_key'],
                'payload_hash' => $hash, 'audit_metadata' => ['channel' => 'in_app', 'actor_type' => $link->relationship_type,
                    'patient_link_id' => $link->public_id], 'created_at' => now('UTC'),
            ]);
            $state = app(CommunicationGovernanceService::class)->state($thread);
            $state->update(['last_activity_at' => now('UTC'), 'status' => $state->status === 'resolved' ? 'open' : $state->status]);
            $this->audit->record('patient.conversation_message.sent', 'allowed', $principal->id, $tenantId, metadata: ['link_id' => $link->public_id]);

            return ['message' => $this->patientMessage($message), 'created' => true];
        }, 3);
    }

    public function registerDevice(PatientPrincipal $principal, int $tenantId, string $patientRef, array $input): array
    {
        $this->only($input, ['token', 'platform', 'push_enabled', 'event_scope', 'opt_in_version', 'acknowledged']);
        $data = Validator::make($input, [
            'token' => ['required', 'string', 'max:512', 'regex:/\A(?:Expo|Exponent)PushToken\[[A-Za-z0-9_-]{8,200}\]\z/'],
            'platform' => ['required', Rule::in(['ios', 'android'])],
            'push_enabled' => ['required', 'accepted'],
            'event_scope' => ['required', Rule::in(['conversation.message_received'])],
            'opt_in_version' => ['required', Rule::in([self::PUSH_OPT_IN_VERSION])],
            'acknowledged' => ['required', 'accepted'],
        ])->validate();

        return DB::transaction(function () use ($principal, $tenantId, $patientRef, $data): array {
            [$link] = $this->patients->resolve($principal, $tenantId, $patientRef, true);
            $tokenHash = hash_hmac('sha256', $data['token'], (string) config('app.key'));
            $device = PatientDevice::query()->where('token_hash', $tokenHash)->lockForUpdate()->first();
            if ($device !== null) {
                abort_unless((int) $device->patient_principal_id === (int) $principal->id, 409, 'This device token is already registered.');
                $device->forceFill(['token_encrypted' => Crypt::encryptString($data['token']), 'platform' => $data['platform'],
                    'status' => 'active', 'last_registered_at' => now('UTC'), 'revoked_at' => null])->save();
            } else {
                $device = PatientDevice::create([
                    'public_id' => (string) Str::uuid(), 'patient_principal_id' => $principal->id,
                    'token_encrypted' => Crypt::encryptString($data['token']), 'token_hash' => $tokenHash,
                    'platform' => $data['platform'], 'status' => 'active', 'last_registered_at' => now('UTC'),
                ]);
            }
            $subscription = PatientDeviceSubscription::query()->where('tenant_id', $tenantId)->where('patient_device_id', $device->id)
                ->where('patient_principal_link_id', $link->id)->where('event_key', 'conversation.message_received')->lockForUpdate()->first();
            $subscription ??= new PatientDeviceSubscription;
            $subscription->forceFill([
                'tenant_id' => $tenantId, 'patient_device_id' => $device->id, 'patient_principal_link_id' => $link->id,
                'event_key' => 'conversation.message_received', 'opt_in_version' => self::PUSH_OPT_IN_VERSION,
                'opted_in_at' => now('UTC'), 'revoked_at' => null,
            ])->save();
            $this->audit->record('patient.device.push_opted_in', 'allowed', $principal->id, $tenantId, metadata: ['link_id' => $link->public_id]);

            return [
                'device_ref' => $device->public_id, 'platform' => $device->platform,
                'push_status' => 'opted_in_delivery_deferred',
                'event_scope' => 'conversation.message_received',
                'delivery_enabled' => false,
            ];
        }, 3);
    }

    public function revokeDevice(PatientPrincipal $principal, int $tenantId, string $patientRef, string $deviceRef): void
    {
        DB::transaction(function () use ($principal, $tenantId, $patientRef, $deviceRef): void {
            [$link] = $this->patients->resolve($principal, $tenantId, $patientRef, true);
            $device = PatientDevice::query()->where('public_id', $deviceRef)->where('patient_principal_id', $principal->id)->lockForUpdate()->firstOrFail();
            PatientDeviceSubscription::query()->where('tenant_id', $tenantId)->where('patient_device_id', $device->id)
                ->where('patient_principal_link_id', $link->id)->whereNull('revoked_at')
                ->update(['revoked_at' => now('UTC'), 'updated_at' => now('UTC')]);
            if (! $device->subscriptions()->whereNull('revoked_at')->exists()) {
                $device->forceFill(['status' => 'revoked', 'revoked_at' => now('UTC')])->save();
            }
            $this->audit->record('patient.device.revoked', 'allowed', $principal->id, $tenantId, metadata: ['link_id' => $link->public_id]);
        }, 3);
    }

    private function patientThread(int $tenantId, int $patientId, int $threadId, bool $lock = false): ConversationThread
    {
        return ConversationThread::query()->with(['state', 'participants' => fn ($query) => $query->active()])
            ->where('tenant_id', $tenantId)->where('patient_id', $patientId)
            ->whereHas('participants', fn ($query) => $query->active()->whereNull('user_id')->where('patient_id', $patientId))
            ->when($lock, fn ($query) => $query->lockForUpdate())->whereKey($threadId)->firstOrFail();
    }

    private function threadSummary(ConversationThread $thread): array
    {
        $staff = $thread->participants->whereNotNull('user_id')->map(function ($participant) {
            $user = User::forCurrentTenant()->find($participant->user_id);

            return $user && $this->messaging->permitted($user, 'patient_view')
                ? ['name' => $user->name] : null;
        })->filter()->values()->all();

        return [
            'thread_id' => $thread->id, 'subject' => $thread->subject, 'use_case' => $thread->use_case,
            'status' => $thread->state?->status ?? 'open', 'staff' => $staff,
            'created_at' => $thread->created_at?->toISOString(),
            'last_activity_at' => $thread->state?->last_activity_at?->toISOString(),
        ];
    }

    private function patientMessage(ConversationMessage $message): array
    {
        $rendered = $this->messaging->render($message);

        return [
            'message_id' => $message->id, 'from' => $message->sender_principal_id === null ? 'clinic' : 'you',
            'body' => $rendered['body'] ?? null, 'kind' => $message->kind,
            'reason' => $rendered['reason'] ?? null, 'redacted' => (bool) ($rendered['redacted'] ?? false),
            'created_at' => $message->created_at?->toISOString(),
        ];
    }

    private function only(array $input, array $allowed): void
    {
        if (array_diff(array_keys($input), $allowed) !== []) {
            throw ValidationException::withMessages(['request' => ['Unsupported patient messaging fields were supplied.']]);
        }
    }
}
