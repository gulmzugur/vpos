<?php

declare(strict_types=1);

namespace Vpos\Tests\Payment;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Vpos\Payment\Action;

final class ActionTest extends TestCase
{
    public function testPostRedirectAndHtmlRendering(): void
    {
        $post = Action::post('https://bank.test/3d', ['key' => 'val"<script>']);
        $html = $post->render();
        self::assertStringContainsString('method="POST"', $html);
        self::assertStringContainsString('val&quot;&lt;script&gt;', $html);
        self::assertStringNotContainsString('<script>">', $html);

        $redirect = Action::redirect('https://bank.test/pay?a=1&b=2');
        $page = $redirect->render();
        self::assertStringContainsString('window.location.replace', $page);
        self::assertStringContainsString('a=1&amp;b=2', $page);

        $raw = Action::html('<div>3DS</div>');
        self::assertSame('<div>3DS</div>', $raw->render());
    }

    public function testRejectsInvalidActionMethod(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Action('DELETE', 'https://bank.test');
    }

    public function testRejectsEmptyUrlForRedirect(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Action::redirect('');
    }

    public function testRejectsEmptyRawHtml(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Action::html('');
    }

    #[Group('security')]
    public function testActionEscapesHtmlOutput(): void
    {
        $action = Action::post('https://bank.test/3d?a=1&b=2', [
            'orderId' => 'S-1" onclick="alert(1)',
        ]);

        $html = $action->render();
        self::assertStringContainsString('action="https://bank.test/3d?a=1&amp;b=2"', $html);
        self::assertStringContainsString('value="S-1&quot; onclick=&quot;alert(1)"', $html);
        self::assertStringNotContainsString('value="S-1" onclick', $html);
    }

    #[Group('security')]
    public function testRejectsInsecureFormDestination(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Action::post('http://bank.test', []);
    }

    #[Group('security')]
    public function testRejectsRelativeRedirect(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Action::redirect('/checkout');
    }

    #[Group('security')]
    public function testActionDetailsAreOnlyRenderedExplicitly(): void
    {
        foreach ([
            Action::redirect('https://bank.test/private'),
            Action::post('https://bank.test', ['token' => 'private']),
            Action::html('<div>private</div>'),
        ] as $action) {
            self::assertStringNotContainsString('private', print_r($action, true));
            self::assertStringNotContainsString('private', json_encode($action, JSON_THROW_ON_ERROR));
            self::assertStringContainsString('private', $action->render());
        }
    }
}
