<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

#[Signature('app:send-test-email')]
#[Description('Send a test email')]
class SendTestEmailCommand extends Command
{
    public function handle(): int
    {
        $recipient = $this->ask('Recipient email');

        if (! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            $this->error('Invalid email address.');

            return self::FAILURE;
        }

        try {
            Mail::raw('Goosak SMTP test email.', function ($message) use ($recipient) {
                $message->to($recipient)
                    ->subject('Goosak SMTP test');
            });

            $this->info("Test email sent to {$recipient}.");

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('Failed to send test email: ' . $e->getMessage());

            return self::FAILURE;
        }
    }
}
