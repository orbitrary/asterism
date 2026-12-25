<?php

declare(strict_types=1);

namespace App\Account;

use App\Configuration\Settings;
use Symfony\Component\Mime\Email;

/** Build a transport from the current encrypted settings only when a message is needed. */
final readonly class SmtpDelivery implements MailDelivery
{
    public function __construct(private Settings $settings)
    {
    }

    public function send(#[\SensitiveParameter] Email $message): void
    {
        try {
            Settings::transport($this->settings->values()['MAILER_DSN'])->send($message);
        } catch (\Throwable) {
            throw new \DomainException('mail_failed');
        }
    }
}
