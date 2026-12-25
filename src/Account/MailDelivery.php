<?php

declare(strict_types=1);

namespace App\Account;

use Symfony\Component\Mime\Email;

/** Synchronous delivery boundary. Do not retain verification links or transport errors. */
interface MailDelivery
{
    /** @throws \DomainException if the transport rejects the message */
    public function send(#[\SensitiveParameter] Email $message): void;
}
