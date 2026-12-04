<?php

declare(strict_types=1);

namespace SymSvel\Module\Brevo\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;
use SymSvel\Module\Brevo\Mail\BrevoIndividualTransportProvider;
use SymSvel\Module\Brevo\Mail\BrevoTransportProvider;
use SymSvel\Module\Mails\Mail\AppIndividualTransportCatalog;
use SymSvel\Module\Mails\Mail\AppIndividualTransportProviderInterface;
use SymSvel\Module\Mails\Mail\AppProviderConfiguration;
use SymSvel\Module\Mails\Mail\MailSender;
use SymSvel\Module\Mails\Mail\MailSenderIdentity;
use SymSvel\Module\Mails\Mail\MailTransportCatalog;
use SymSvel\Module\Mails\Mail\RenderedMail;

final class BrevoIndividualTransportProviderTest extends TestCase
{
    protected function setUp(): void
    {
        if (!interface_exists(AppIndividualTransportProviderInterface::class)) {
            if (getenv('SYMSVEL_REQUIRE_INDIVIDUAL_MAILS') === '1') self::fail('Candidate Mails contract missing.');
            self::markTestSkipped('Legacy Mails intentionally has no individual provider contract.');
        }
    }

    public function testRealBridgeUsesOnlyAdmittedIndividualCredentialsForEverySend(): void
    {
        $requests = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            self::assertSame('POST', $method);
            self::assertSame('https://api.brevo.com/v3/smtp/email', $url);
            self::assertSame(0, $options['max_redirects']);
            self::assertSame(15.0, $options['max_duration']);
            $requests[] = [$options['normalized_headers']['api-key'] ?? [], json_decode((string) $options['body'], true, 512, JSON_THROW_ON_ERROR)];
            return new MockResponse('{"messageId":"<message@example.test>"}', ['http_code' => 201]);
        });
        $provider = new BrevoIndividualTransportProvider($client);
        $catalog = $this->catalogue($provider, 'prod');
        $mail = new RenderedMail('Test', '<p>Test</p>', 'Test');
        foreach (['a', 'b', 'a'] as $owner) {
            $catalog->send(new AppProviderConfiguration('brevo', ['api_key' => 'fixture-'.$owner]), $mail,
                $owner.'@example.test', new MailSenderIdentity($owner.'@example.test', strtoupper($owner)));
        }
        self::assertCount(3, $requests);
        foreach (['a', 'b', 'a'] as $i => $owner) {
            self::assertContains('api-key: fixture-'.$owner, $requests[$i][0]);
            self::assertSame([['email' => $owner.'@example.test']], $requests[$i][1]['to']);
            self::assertSame(['email' => $owner.'@example.test', 'name' => strtoupper($owner)], $requests[$i][1]['sender']);
        }
    }

    public function testBilingualCatalogueAndExactSchema(): void
    {
        $provider = new BrevoIndividualTransportProvider(new MockHttpClient());
        $fr = $this->catalogue($provider, 'prod')->describe('fr');
        $en = $this->catalogue($provider, 'prod')->describe('en');
        self::assertSame([['id' => 'brevo', 'label' => 'Brevo (API transactionnelle)', 'fields' => [
            ['key' => 'api_key', 'label' => 'Clé API Brevo', 'type' => 'password'],
        ]]], $fr);
        self::assertSame('Brevo API key', $en[0]['fields'][0]['label']);
        self::assertSame($en, $this->catalogue($provider, 'prod')->describe('de'));
        self::assertSame(['mailpit', 'mailhog', 'smtp4dev', 'mailtrap', 'brevo'], array_column($this->catalogue($provider, 'dev')->describe('en'), 'id'));
        self::assertSame(array_keys(require dirname(__DIR__, 2).'/translations/mails.en.php'),
            array_keys(require dirname(__DIR__, 2).'/translations/mails.fr.php'));
        $this->expectException(\InvalidArgumentException::class);
        $provider->validate(['api_key' => 'fixture', 'host' => 'localhost']);
    }

    public function testFailureDoesNotExposeRemoteResponseOrCredential(): void
    {
        $provider = new BrevoIndividualTransportProvider(new MockHttpClient(
            new MockResponse('{"message":"fixture-secret"}', ['http_code' => 401])));
        try {
            $provider->send(['api_key' => 'fixture-secret'], new RenderedMail('Test', '<p>Test</p>', 'Test'),
                'owner@example.test', new MailSenderIdentity('owner@example.test'));
            self::fail('Expected masked provider failure.');
        } catch (\RuntimeException $e) {
            self::assertSame('test_transport_failed', $e->getMessage());
            self::assertNull($e->getPrevious());
        }
    }

    private function catalogue(BrevoIndividualTransportProvider $provider, string $environment): AppIndividualTransportCatalog
    {
        $translator = new Translator('en');
        $translator->addLoader('array', new ArrayLoader());
        foreach (['en', 'fr'] as $locale) {
            $translator->addResource('array', require dirname(__DIR__, 2).'/translations/mails.'.$locale.'.php', $locale, 'mails');
        }
        return new AppIndividualTransportCatalog(new MailTransportCatalog([new BrevoTransportProvider()], $environment),
            new MailSender($this->createMock(MailerInterface::class)), $translator, [$provider]);
    }
}
