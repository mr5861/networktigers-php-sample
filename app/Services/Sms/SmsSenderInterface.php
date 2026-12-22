<?php

namespace App\Services\Sms;

interface SmsSenderInterface
{
    public function isConfigured(): bool;

    public function send(string $recipient, string $message, string $category = 'general'): bool;
}
