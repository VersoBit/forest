<?php

namespace Forest\Alerting\Infrastructure\Senders;

use Forest\Alerting\Application\AlertMessage;
use Forest\Alerting\Application\Mail\AlertMail;
use Forest\Alerting\Domain\Enums\ChannelType;
use Illuminate\Support\Facades\Mail;
use Throwable;

/** Email via the application mailer. Config: {recipients: list<email>}. */
final class EmailSender implements ChannelSender
{
    public function type(): ChannelType
    {
        return ChannelType::Email;
    }

    public function rules(): array
    {
        return [
            'config.recipients' => ['required', 'array', 'min:1', 'max:20'],
            'config.recipients.*' => ['required', 'email:rfc', 'max:255', 'distinct'],
        ];
    }

    public function secretKeys(): array
    {
        return [];
    }

    public function mask(array $config): array
    {
        return $config;
    }

    public function send(array $config, AlertMessage $message): void
    {
        try {
            Mail::to(array_values((array) $config['recipients']))->send(new AlertMail($message));
        } catch (Throwable $e) {
            throw new DeliveryFailed('Mail transport failed: '.$e->getMessage(), previous: $e);
        }
    }
}
