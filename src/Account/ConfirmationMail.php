<?php

declare(strict_types=1);

namespace App\Account;

use App\Configuration\ConfigLoader;
use App\Configuration\Settings;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Fixed placeholders and escaped values only. A deployment template cannot execute code. */
final readonly class ConfirmationMail
{
    public function __construct(
        private Settings $settings,
        private ConfigLoader $config,
        private TranslatorInterface $translator,
        private MailDelivery $delivery,
        #[Autowire('%kernel.project_dir%')] private string $root,
    ) {
    }

    public function enabled(): bool
    {
        return '' !== $this->settings->values()['MAILER_DSN'];
    }

    /** Never derive verification links from incoming Host or forwarded headers. */
    public function send(string $purpose, string $address, #[\SensitiveParameter] string $token): void
    {
        $base = $this->config->load()->security->origin ?? throw new \DomainException('missing_origin');
        $url = $base . '/verify?token=' . $token;
        $locale = $this->translator->getLocale();
        $values = ['{{email}}' => $address, '{{url}}' => $url, '{{language}}' => str_replace('_', '-', $locale)];
        foreach (['subject', 'message', 'action', 'expiry', 'ignore'] as $name) {
            $key = 'message' === $name ? $purpose : $name;
            $values['{{' . $name . '}}'] = $this->translator->trans('mail.' . $key);
        }
        $html = strtr($this->template($locale), array_map(
            static fn (string $value) => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            $values
        ));
        $text = implode("\n\n", [
            $values['{{message}}'], $address, $url, $values['{{expiry}}'], $values['{{ignore}}'],
        ]);
        $from = $this->settings->values()['MAILER_FROM'] ?: 'noreply@' . parse_url($base, PHP_URL_HOST);
        $message = (new Email())->from($from)->to($address)->subject($values['{{subject}}'])->text($text)->html($html);
        $this->delivery->send($message);
    }

    /** Prefer the translated site override, then the site default, then the packaged example. */
    private function template(string $locale): string
    {
        $suffixes = preg_match('/\A[a-z]{2,3}(?:_[A-Z]{2})?\z/', $locale) ? [".$locale", ''] : [''];
        foreach ($suffixes as $suffix) {
            $file = "$this->root/mail-template$suffix.html";
            if (is_file($file) && !is_link($file) && filesize($file) < 131072 && ($html = file_get_contents($file))) {
                return $html;
            }
        }

        return file_get_contents("$this->root/resources/mail-template.html.sample");
    }
}
