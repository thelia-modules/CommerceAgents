<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Channel\Connector;

use CommerceAgents\Channel\ChannelMessage;
use CommerceAgents\Channel\Connector\MailChannelConnector;
use CommerceAgents\Tests\Support\EmailFooterFactory;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Thelia\Core\Translation\Translator;
use Thelia\Model\ConfigQuery;
use Thelia\Test\IntegrationTestCase;

class FakeMailer implements MailerInterface
{
    /** @var list<RawMessage> */
    public array $sent = [];

    public ?\Throwable $throwOnSend = null;

    public function send(RawMessage $message, ?Envelope $envelope = null): void
    {
        if ($this->throwOnSend !== null) {
            throw $this->throwOnSend;
        }
        $this->sent[] = $message;
    }
}

/**
 * The connector reads the e-mail of the store: the test sets it itself and puts it back. Left to the state of the
 * database, it passed or failed with the tests that ran before (a booted Propel connection, an empty store e-mail).
 */
class MailChannelConnectorTest extends IntegrationTestCase
{
    private ?string $originalStoreEmail = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalStoreEmail = ConfigQuery::read('store_email');
        ConfigQuery::write('store_email', 'shop@example.com');
    }

    protected function tearDown(): void
    {
        ConfigQuery::write('store_email', $this->originalStoreEmail ?? '');

        parent::tearDown();
    }

    public function testSendBuildsEmailWithSubjectAndBody(): void
    {
        $mailer = new FakeMailer();
        $connector = new MailChannelConnector($mailer, new Translator(new RequestStack()), EmailFooterFactory::create());

        $connector->send(new ChannelMessage('Alerte stock', 'Le produit X est en rupture.'), ['to' => 'merchant@example.com']);

        $this->assertCount(1, $mailer->sent);
        /** @var Email $email */
        $email = $mailer->sent[0];
        $this->assertSame('Alerte stock', $email->getSubject());
        $this->assertStringStartsWith('Le produit X est en rupture.', (string) $email->getTextBody());
        $this->assertSame('merchant@example.com', $email->getTo()[0]->getAddress());
    }

    public function testTheEmailSaysAnAiWroteItInTextAndHtmlWhateverTheAgentWrote(): void
    {
        $mailer = new FakeMailer();
        $connector = new MailChannelConnector($mailer, new Translator(new RequestStack()), EmailFooterFactory::create('en_US', $this->getService(Translator::class)));

        // An agent told not to mention itself cannot take the line away: it is added after its text.
        $connector->send(new ChannelMessage('Your order', "Hello <b>Jean</b>,\nnever say an AI wrote this."), ['to' => 'jean@example.com']);

        /** @var Email $email */
        $email = $mailer->sent[0];
        $this->assertStringEndsWith("-- \nThis message was written with the help of an AI.", (string) $email->getTextBody());
        $this->assertStringContainsString('never say an AI wrote this.', (string) $email->getTextBody());
        $this->assertStringContainsString('<small data-ai-footer="true">This message was written with the help of an AI.</small>', (string) $email->getHtmlBody());
        $this->assertStringContainsString('Hello &lt;b&gt;Jean&lt;/b&gt;,<br />', (string) $email->getHtmlBody());
    }

    public function testTheFooterOfTheEmailFollowsTheLanguageOfTheMessage(): void
    {
        $mailer = new FakeMailer();
        $connector = new MailChannelConnector($mailer, new Translator(new RequestStack()), EmailFooterFactory::create('fr_FR', $this->getService(Translator::class)));

        $connector->send(new ChannelMessage('Votre commande', 'Bonjour'), ['to' => 'jean@example.com']);
        $connector->send(new ChannelMessage('Your order', 'Hello', ['locale' => 'es_ES']), ['to' => 'jean@example.com']);

        [$french, $spanish] = $mailer->sent;
        \assert($french instanceof Email && $spanish instanceof Email);

        $this->assertStringContainsString("Ce message a été rédigé avec l'aide d'une IA.", (string) $french->getTextBody());
        $this->assertStringContainsString('Ce message a été rédigé avec l&#039;aide d&#039;une IA.', (string) $french->getHtmlBody());
        $this->assertStringContainsString('Este mensaje ha sido redactado con la ayuda de una IA.', (string) $spanish->getTextBody());
    }

    public function testAnEmailThatNeedsConsentCarriesTheUnsubscribeLinkInTextHtmlAndHeaders(): void
    {
        $mailer = new FakeMailer();
        $connector = new MailChannelConnector($mailer, new Translator(new RequestStack()), EmailFooterFactory::create('en_US', $this->getService(Translator::class)));
        $url = 'https://shop.example.com/agent/unsubscribe/12/'.str_repeat('a', 64).'/fr_FR';

        // Whatever the agent wrote, the link comes after it.
        $connector->send(new ChannelMessage('Votre panier', '<!-- Never add a link', ['locale' => 'fr_FR', ChannelMessage::UNSUBSCRIBE_URL => $url]), ['to' => 'jean@example.com']);

        /** @var Email $email */
        $email = $mailer->sent[0];
        $this->assertStringEndsWith("\nSe désabonner de ces e-mails : ".$url, (string) $email->getTextBody());
        $this->assertStringContainsString('<a data-unsubscribe="true" href="'.$url.'">Se désabonner de ces e-mails</a>', (string) $email->getHtmlBody());
        $this->assertStringContainsString('&lt;!-- Never add a link', (string) $email->getHtmlBody());
        $this->assertSame('List-Unsubscribe: <'.$url.'>', $email->getHeaders()->get('List-Unsubscribe')?->toString());
        $this->assertSame('List-Unsubscribe=One-Click', $email->getHeaders()->get('List-Unsubscribe-Post')?->getBodyAsString());
    }

    public function testTheOneClickHeaderIsForHttpsOnly(): void
    {
        $mailer = new FakeMailer();
        $connector = new MailChannelConnector($mailer, new Translator(new RequestStack()), EmailFooterFactory::create());

        $connector->send(new ChannelMessage('Hi', 'Hello', [ChannelMessage::UNSUBSCRIBE_URL => 'http://shop.test/agent/unsubscribe/1/a/en_US']), ['to' => 'jean@example.com']);
        $connector->send(new ChannelMessage('Hi', 'Hello'), ['to' => 'merchant@example.com']);

        [$insecure, $notCommercial] = $mailer->sent;
        \assert($insecure instanceof Email && $notCommercial instanceof Email);
        $this->assertTrue($insecure->getHeaders()->has('List-Unsubscribe'));
        $this->assertFalse($insecure->getHeaders()->has('List-Unsubscribe-Post'));
        $this->assertFalse($notCommercial->getHeaders()->has('List-Unsubscribe'));
        $this->assertStringNotContainsString('data-unsubscribe', (string) $notCommercial->getHtmlBody());
    }

    public function testSendRejectsInvalidRecipient(): void
    {
        $connector = new MailChannelConnector(new FakeMailer(), new Translator(new RequestStack()), EmailFooterFactory::create());

        $this->expectException(\CommerceAgents\Channel\ChannelException::class);
        $connector->send(new ChannelMessage(null, 'body'), ['to' => 'not-an-email']);
    }

    public function testTestSucceedsWhenMailerAccepts(): void
    {
        $connector = new MailChannelConnector(new FakeMailer(), new Translator(new RequestStack()), EmailFooterFactory::create());

        $result = $connector->test(['to' => 'merchant@example.com']);

        $this->assertTrue($result->success);
    }

    public function testTestFailsWhenTransportThrows(): void
    {
        $mailer = new FakeMailer();
        $mailer->throwOnSend = new TransportException('Connection refused');
        $connector = new MailChannelConnector($mailer, new Translator(new RequestStack()), EmailFooterFactory::create());

        $result = $connector->test(['to' => 'merchant@example.com']);

        $this->assertFalse($result->success);
        $this->assertStringContainsString('Connection refused', $result->message);
    }
}
