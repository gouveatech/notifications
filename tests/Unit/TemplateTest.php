<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Tests\Unit;

use GouveaTech\Notifications\Exception\InvalidNotificationException;
use GouveaTech\Notifications\Exception\TemplateException;
use GouveaTech\Notifications\Notification;
use GouveaTech\Notifications\NotificationRecipient;
use GouveaTech\Notifications\Security\ActionLinkPolicy;
use GouveaTech\Notifications\Template\LocalizedTemplate;
use GouveaTech\Notifications\Template\PlaceholderTemplate;
use GouveaTech\Notifications\Template\TemplateRegistry;
use GouveaTech\Notifications\Template\TemplateRequest;
use GouveaTech\Notifications\Tests\Support\Scenario;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TemplateTest extends TestCase
{
    /** @param array<string, mixed> $data */
    private static function request(array $data, string $locale = 'pt-BR', string $name = 'Ana'): TemplateRequest
    {
        return new TemplateRequest(Notification::create('order.shipped', $data, ['mail']), NotificationRecipient::create('u1', null, $name), 'mail', $locale);
    }

    public function testRendersEveryPartWithItsOwnEncoding(): void
    {
        $message = Scenario::template()->render(self::request(['order' => 'A 10/01']));

        self::assertSame('Pedido A 10/01 enviado', $message->subject);
        self::assertSame('Olá, Ana! O pedido A 10/01 saiu para entrega.', $message->text);
        self::assertSame('<p>Olá, Ana! O pedido <strong>A 10/01</strong> saiu para entrega.</p>', $message->html);
        self::assertSame('/pedidos/A%2010%2F01', $message->actionUrl);
        self::assertSame(['order' => 'A 10/01'], $message->data);
    }

    public function testHtmlValuesAreEscapedAgainstXss(): void
    {
        $message = Scenario::template()->render(self::request(['order' => '<script>alert(1)</script>"\'&'], 'pt-BR', '<img src=x onerror=alert(1)>'));

        self::assertNotNull($message->html);
        self::assertStringNotContainsString('<script>', $message->html);
        self::assertStringNotContainsString('<img', $message->html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;&quot;&apos;&amp;', $message->html);
    }

    public function testValuesAreNeverReparsedAsTemplates(): void
    {
        $template = new PlaceholderTemplate('{{ order }}', 'Code: {{ order }}');
        $message = $template->render(self::request(['order' => '{{ secret }}', 'secret' => 'top-secret']));

        self::assertSame('Code: {{ secret }}', $message->text);
        self::assertStringNotContainsString('top-secret', $message->text);
    }

    public function testNestedKeysAndScalarTypes(): void
    {
        $template = new PlaceholderTemplate('{{ order.number }}', '{{ order.total }} {{ order.paid }} {{ order.items }}');
        $message = $template->render(self::request(['order' => ['number' => 'A-1', 'total' => 10.0, 'paid' => true, 'items' => 3]]));

        self::assertSame('A-1', $message->subject);
        self::assertSame('10.0 true 3', $message->text);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function badVariables(): iterable
    {
        yield 'missing' => [[]];
        yield 'array value' => [['order' => ['a' => 1]]];
        yield 'null value' => [['order' => null]];
        yield 'line break in subject' => [['order' => "A1\r\nBcc: x@example.net"]];
    }

    /** @param array<string, mixed> $data */
    #[DataProvider('badVariables')]
    public function testBadVariablesFailInsteadOfRenderingGaps(array $data): void
    {
        $this->expectException(TemplateException::class);
        Scenario::template()->render(self::request($data));
    }

    public function testMalformedPlaceholdersAreRefusedAtConstruction(): void
    {
        $this->expectException(TemplateException::class);
        new PlaceholderTemplate('Hi {{ name | raw }}', 'x');
    }

    /** @return iterable<string, array{string}> */
    public static function hostileLinks(): iterable
    {
        yield 'javascript' => ['javascript:alert(1)'];
        yield 'data' => ['data:text/html,<script>alert(1)</script>'];
        yield 'protocol relative' => ['//evil.example/x'];
        yield 'backslash' => ['/\\evil.example'];
        yield 'http' => ['http://app.example.com/x'];
        yield 'other origin' => ['https://evil.example/x'];
        yield 'user info' => ['https://app.example.com@evil.example/x'];
        yield 'whitespace' => ["/x\ty"];
        yield 'file' => ['file:///etc/passwd'];
    }

    #[DataProvider('hostileLinks')]
    public function testActionLinkPolicyRefusesHostileLinks(string $link): void
    {
        $this->expectException(InvalidNotificationException::class);
        (new ActionLinkPolicy(['https://app.example.com']))->validate($link);
    }

    public function testActionLinkPolicyAcceptsAllowedLinks(): void
    {
        $policy = new ActionLinkPolicy(['https://app.example.com', 'https://portal.example.com:8443/']);

        self::assertSame('/orders/1', $policy->validate('/orders/1'));
        self::assertSame('https://app.example.com/orders/1?x=1', $policy->validate('https://app.example.com/orders/1?x=1'));
        self::assertSame('https://portal.example.com:8443/a', $policy->validate('https://portal.example.com:8443/a'));
    }

    public function testTemplateActionLinkGoesThroughThePolicy(): void
    {
        $template = new PlaceholderTemplate('s', 't', null, 'https://{{ host }}/x', new ActionLinkPolicy(['https://app.example.com']));

        self::assertSame('https://app.example.com/x', $template->render(self::request(['host' => 'app.example.com']))->actionUrl);
        $this->expectException(TemplateException::class);
        $template->render(self::request(['host' => 'evil.example']));
    }

    public function testLocalizedTemplateFollowsTheLocaleChain(): void
    {
        $template = new LocalizedTemplate([
            'pt' => new PlaceholderTemplate('Olá', 'pt'),
            'en' => new PlaceholderTemplate('Hello', 'en'),
            'es-MX' => new PlaceholderTemplate('Hola', 'es-MX'),
        ], ['en']);

        self::assertSame('Olá', $template->render(self::request([], 'pt-BR'))->subject);
        self::assertSame('Hola', $template->render(self::request([], 'es-MX'))->subject);
        self::assertSame('Hello', $template->render(self::request([], 'fr-FR'))->subject);
        $this->expectException(TemplateException::class);
        (new LocalizedTemplate(['pt' => new PlaceholderTemplate('a', 'b')], []))->render(self::request([], 'de'));
    }

    public function testRegistryUsesChannelSpecificThenWildcard(): void
    {
        $specific = new PlaceholderTemplate('mail', 'x');
        $wildcard = new PlaceholderTemplate('any', 'x');
        $registry = (new TemplateRegistry())->register('order.shipped', 'mail', $specific)->register('order.shipped', '*', $wildcard);

        self::assertSame($specific, $registry->find('order.shipped', 'mail'));
        self::assertSame($wildcard, $registry->find('order.shipped', 'in_app'));
        self::assertNull($registry->find('order.paid', 'mail'));
        $this->expectException(\LogicException::class);
        $registry->register('order.shipped', 'mail', $specific);
    }
}
