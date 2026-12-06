<?php

declare(strict_types=1);

namespace SymSvel\Module\Brevo\Mail;

use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Mailer\Bridge\Brevo\Transport\BrevoTransportFactory;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use SymSvel\Module\Mails\Mail\AppIndividualTransportProviderInterface;
use SymSvel\Module\Mails\Mail\MailSenderIdentity;
use SymSvel\Module\Mails\Mail\RenderedMail;

/** Separate from global Settings. Never reuse credentials across accounts. */
final readonly class BrevoIndividualTransportProvider implements AppIndividualTransportProviderInterface
{
    /** No injected framework traceable client in production. Optional client is for isolated tests. */
    public function __construct(private ?HttpClientInterface $client = null) {}

    public function id(): string { return 'brevo'; }

    public function labelKey(): string { return 'individual_transport.brevo'; }

    public function fields(): array
    {
        return ['api_key' => ['label' => 'individual_transport.brevo.api_key', 'type' => 'password']];
    }

    public function validate(#[\SensitiveParameter] array $parameters): void
    {
        // Syntax only: the provider verifies the actual key on explicit test.
        if (array_keys($parameters) !== ['api_key'] || !is_string($parameters['api_key'])
            || !preg_match('/^[\x21-\x7e]{1,1024}$/D', $parameters['api_key'])) {
            throw new \InvalidArgumentException('invalid_individual_transport');
        }
    }

    public function send(#[\SensitiveParameter] array $parameters, RenderedMail $mail, string $recipient, MailSenderIdentity $identity): void
    {
        $this->validate($parameters);
        try {
            // Fixed official endpoint, no browser-controlled host or DSN, no
            // redirects, bounded network time and no shared profiler/logger.
            $client = ($this->client ?? HttpClient::create())->withOptions([
                'max_redirects' => 0, 'timeout' => 8.0, 'max_duration' => 15.0,
                'verify_peer' => true, 'verify_host' => true,
            ]);
            $transport = (new BrevoTransportFactory(client: $client))
                ->create(new Dsn('brevo+api', 'default', $parameters['api_key']));
            $message = (new Email())
                ->from(new Address($identity->email, $identity->name))
                ->to($recipient)->subject($mail->subject)->html($mail->html)->text($mail->text);
            $transport->send($message);
        } catch (\Throwable) {
            // Do not retain the underlying API response, request or trace.
            throw new \RuntimeException('test_transport_failed');
        }
    }
}
