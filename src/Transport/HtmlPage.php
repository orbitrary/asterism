<?php

declare(strict_types=1);

namespace App\Transport;

use App\Update\UpdateResult;
use App\Version;

/** Render the bundled browser views inside the shared Asterism layout. */
enum HtmlPage: string
{
    case Status = 'status';
    case Consent = 'consent';
    case Credential = 'credential';
    case CredentialResult = 'credential-result';
    case ConfirmationLogin = 'confirmation-login';
    case Confirmation = 'confirmation';
    case ConfirmationResult = 'confirmation-result';
    case AuthorizationError = 'authorization-error';

    /**
     * Escape text in one pass so inserted values cannot expand placeholders.
     * Only the status page accepts release notes.
     *
     * @param array<string, string> $fields Placeholder to plain text
     */
    public function render(
        #[\SensitiveParameter] array $fields,
        bool $ldap = false,
        ?UpdateResult $update = null,
        bool $manual = false,
    ): string {
        $directory = __DIR__ . '/../../resources/';
        $layout = file_get_contents($directory . 'page.html');
        $version = 'Asterism v' . htmlspecialchars(Version::current(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $content = file_get_contents($directory . $this->value . '.html');
        $values = array_map(
            static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            $fields
        );
        if (self::Consent === $this) {
            $values['{{login}}'] = $ldap ? file_get_contents($directory . 'ldap.html') : '';
        } elseif (self::Status === $this) {
            $values['{{update}}'] = $update?->notice ? UpdatePanel::render($update->notice) : '';
            $values['{{feedback}}'] = $manual && $update ? UpdatePanel::feedback($update) : '';
            if ($update) {
                $version = '<button type="submit" form="status-check" formmethod="post" name="check" value="updates" '
                    . 'title="Click to check for updates" aria-label="' . $version . ' (Check for updates)">'
                    . $version . '</button>';
            }
        }

        return strtr($layout, [
            '{{content}}' => strtr($content, $values),
            '{{version}}' => $version,
        ]);
    }
}
