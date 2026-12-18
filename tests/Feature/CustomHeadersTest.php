<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Motomedialab\Smtp2Go\Exceptions\Smtp2GoException;
use Symfony\Component\Mime\Address;
use Tests\TestCase;

class CustomHeadersTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Config::set('mail.from', [
            'address' => 'test@test.com',
            'name' => 'Testing!',
        ]);

        Config::set('mail.mailers.smtp2go', [
            'transport' => 'smtp2go',
            'api_key' => 'test_key',
        ]);

        Http::fake(fn () => $this->response ?? Http::response([
            'data' => [
                'succeeded' => 1,
                'email_id' => '1abcde-fghij-2klmno',
            ],
        ]));
    }

    /**
     * The API response for the test to send, when not a successful one.
     */
    protected mixed $response = null;

    public function test_headers_added_to_the_message_are_forwarded()
    {
        $this->sendRaw(function (Message $message) {
            $message->getHeaders()->addTextHeader('X-Campaign-Id', 'spring-sale');
            $message->getHeaders()->addTextHeader('List-Unsubscribe', '<https://example.com/unsubscribe>');
        });

        $this->assertSame([
            ['header' => 'X-Campaign-Id', 'value' => 'spring-sale'],
            ['header' => 'List-Unsubscribe', 'value' => '<https://example.com/unsubscribe>'],
        ], $this->sentHeaders());
    }

    public function test_mailable_headers_are_forwarded()
    {
        $this->sendTaggedMailable();

        $this->assertSame([
            ['header' => 'Message-Id', 'value' => '<custom-id@example.com>'],
            ['header' => 'References', 'value' => '<previous-id@example.com>'],
            ['header' => 'X-Campaign-Id', 'value' => 'spring-sale'],
        ], $this->sentHeaders());
    }

    public function test_tags_and_metadata_are_not_sent_by_default()
    {
        // SMTP2Go can only deliver them as headers any recipient can read
        $this->sendTaggedMailable();

        $names = array_column($this->sentHeaders(), 'header');

        $this->assertNotContains('X-Tag', $names);
        $this->assertNotContains('X-Metadata-user_id', $names);
    }

    public function test_tags_and_metadata_are_sent_when_enabled()
    {
        Config::set('mail.mailers.smtp2go.send_tags_and_metadata', true);

        $this->sendTaggedMailable();

        $headers = $this->sentHeaders();

        foreach ([
            ['header' => 'X-Tag', 'value' => 'welcome'],
            ['header' => 'X-Tag', 'value' => 'onboarding'],
            ['header' => 'X-Metadata-user_id', 'value' => '42'],
            ['header' => 'X-Campaign-Id', 'value' => 'spring-sale'],
        ] as $expected) {
            $this->assertContains($expected, $headers);
        }
    }

    public function test_an_x_tag_header_added_by_hand_is_sent_by_default()
    {
        $this->sendRaw(fn (Message $message) => $message->getHeaders()->addTextHeader('X-Tag', 'set-by-hand'));

        $this->assertSame([
            ['header' => 'X-Tag', 'value' => 'set-by-hand'],
        ], $this->sentHeaders());
    }

    public function test_reply_to_is_forwarded()
    {
        $this->sendRaw(fn (Message $message) => $message->replyTo('support@example.com', 'Support Team'));

        $this->assertSame([
            ['header' => 'Reply-To', 'value' => 'Support Team <support@example.com>'],
        ], $this->sentHeaders());
    }

    public function test_only_the_first_reply_to_address_is_sent()
    {
        // SMTP2Go delivers only the first Reply-To address, dropping the rest
        $this->sendRaw(fn (Message $message) => $message->getSymfonyMessage()->replyTo(
            new Address('support@example.com', 'Support'),
            'sales@example.com'
        ));

        $this->assertSame([
            ['header' => 'Reply-To', 'value' => 'Support <support@example.com>'],
        ], $this->sentHeaders());
    }

    public function test_reply_to_names_are_encoded()
    {
        $this->sendRaw(fn (Message $message) => $message->replyTo('support@example.com', 'José'));

        $this->assertSame([
            ['header' => 'Reply-To', 'value' => '=?utf-8?Q?Jos=C3=A9?= <support@example.com>'],
        ], $this->sentHeaders());
    }

    public function test_header_values_up_to_255_bytes_are_sent()
    {
        Log::spy();

        $this->sendRaw(fn (Message $message) => $message->getHeaders()
            ->addTextHeader('X-At-Limit', str_repeat('a', 255)));

        $this->assertSame([
            ['header' => 'X-At-Limit', 'value' => str_repeat('a', 255)],
        ], $this->sentHeaders());

        Log::shouldNotHaveReceived('warning');
    }

    public function test_header_values_over_255_bytes_are_left_out_and_logged()
    {
        Log::spy();

        $this->sendRaw(function (Message $message) {
            $message->getHeaders()->addTextHeader('X-Kept', 'yes');
            $message->getHeaders()->addTextHeader('X-Over-Limit', str_repeat('secret', 42).'xxxx');
        });

        // the email is still sent, without the over-limit header
        $this->assertSame([
            ['header' => 'X-Kept', 'value' => 'yes'],
        ], $this->sentHeaders());

        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context) => str_contains($message, '"X-Over-Limit"')
                && str_contains($message, '256 bytes')
                && ! str_contains($message, 'secret')
                && $context === ['header' => 'X-Over-Limit', 'bytes' => 256]
        );
    }

    public function test_the_limit_applies_to_the_encoded_value()
    {
        Log::spy();

        // 119 bytes of text, 250 once encoded: sent
        $fits = str_repeat('Café ', 20);
        // 125 bytes of text, well under the limit, but 260 once encoded: left out
        $over = str_repeat('Café ', 21);

        $this->sendRaw(function (Message $message) use ($fits, $over) {
            $message->getHeaders()->addTextHeader('X-Fits', $fits);
            $message->getHeaders()->addTextHeader('X-Over', $over);
        });

        $headers = $this->sentHeaders();

        $this->assertSame(['X-Fits'], array_column($headers, 'header'));
        $this->assertSame(trim($fits), iconv_mime_decode($headers[0]['value'], 0, 'UTF-8'));

        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context) => $context['header'] === 'X-Over'
        );
    }

    public function test_headers_the_api_carries_or_refuses_are_not_forwarded()
    {
        $this->sendRaw(function (Message $message) {
            $message->cc('manager@example.com')
                ->bcc('hidden@example.com')
                ->sender('bounces@test.com')
                ->returnPath('bounces@test.com');

            $headers = $message->getHeaders();
            $headers->addTextHeader('MIME-Version', '1.0');
            $headers->addParameterizedHeader('Content-Type', 'text/plain', ['charset' => 'utf-8']);
            $headers->addTextHeader('Content-Transfer-Encoding', 'quoted-printable');
            $headers->addTextHeader('X-Kept', 'yes');
        });

        $this->assertSame([
            ['header' => 'X-Kept', 'value' => 'yes'],
        ], $this->sentHeaders());

        Http::assertSent(fn ($request) => $request['cc'] === ['manager@example.com']
            && $request['bcc'] === ['hidden@example.com']
            && ! str_contains(json_encode($request['custom_headers']), 'hidden@example.com'));
    }

    public function test_headers_owned_by_the_relay_are_not_forwarded()
    {
        // SMTP2Go dates and signs the message it builds, so a Date would be
        // duplicated and a DKIM signature over the original body would fail
        $this->sendRaw(function (Message $message) {
            $message->getSymfonyMessage()->date(new \DateTimeImmutable('2026-01-01 00:00:00'));

            $headers = $message->getHeaders();
            $headers->addTextHeader('Received', 'from app.example.com by mail.example.com');
            $headers->addTextHeader('DKIM-Signature', 'v=1; a=rsa-sha256; d=example.com; s=default');
            $headers->addTextHeader('X-Kept', 'yes');
        });

        $this->assertSame([
            ['header' => 'X-Kept', 'value' => 'yes'],
        ], $this->sentHeaders());
    }

    public function test_long_references_keep_the_thread_root_and_the_latest_replies()
    {
        Log::spy();

        $ids = array_map(fn (int $i): string => "reply-$i-".str_repeat('a', 20).'@mail.example.com', range(0, 7));

        $this->sendRaw(fn (Message $message) => $message->getHeaders()->addIdHeader('References', $ids));

        [$references] = $this->sentHeaders();
        $sent = explode(' ', $references['value']);

        $this->assertSame('References', $references['header']);
        $this->assertLessThanOrEqual(255, strlen($references['value']));
        $this->assertSame('<'.$ids[0].'>', $sent[0]);
        $this->assertSame('<'.$ids[7].'>', end($sent));
        $this->assertNotContains('<'.$ids[1].'>', $sent);
        $this->assertSame(array_map(fn (string $id): string => "<$id>", array_slice($ids, -(count($sent) - 1))), array_slice($sent, 1));

        Log::shouldNotHaveReceived('warning');
    }

    public function test_reply_to_is_cut_to_its_first_address_before_the_limit_is_checked()
    {
        Log::spy();

        $this->sendRaw(fn (Message $message) => $message->getSymfonyMessage()->replyTo(
            new Address('support@example.com', 'Support'),
            new Address('sales@example.com', str_repeat('Sales ', 50))
        ));

        $this->assertSame([
            ['header' => 'Reply-To', 'value' => 'Support <support@example.com>'],
        ], $this->sentHeaders());

        Log::shouldNotHaveReceived('warning');
    }

    public function test_header_values_are_trimmed_and_unfolded()
    {
        // long enough for Symfony to fold it, short enough to fit the limit
        $long = str_repeat('Café crème brûlée ', 4);

        $this->sendRaw(function (Message $message) use ($long) {
            $message->getHeaders()->addTextHeader('X-Padded', '  padded value  ');
            $message->getHeaders()->addTextHeader('X-Long-Unicode', $long);
        });

        [$padded, $unicode] = $this->sentHeaders();

        $this->assertSame(['header' => 'X-Padded', 'value' => 'padded value'], $padded);

        $this->assertSame('X-Long-Unicode', $unicode['header']);
        $this->assertStringNotContainsString("\r", $unicode['value']);
        $this->assertStringNotContainsString("\n", $unicode['value']);
        $this->assertSame($unicode['value'], trim($unicode['value']));
        $this->assertSame(trim($long), iconv_mime_decode($unicode['value'], 0, 'UTF-8'));
    }

    public function test_headers_without_a_value_are_not_forwarded()
    {
        $this->sendRaw(function (Message $message) {
            $message->getHeaders()->addTextHeader('X-Empty', '   ');
            $message->getHeaders()->addTextHeader('X-Kept', 'yes');
        });

        $this->assertSame([
            ['header' => 'X-Kept', 'value' => 'yes'],
        ], $this->sentHeaders());
    }

    public function test_custom_headers_are_omitted_when_there_are_none()
    {
        $this->sendRaw(fn () => null);

        Http::assertSent(fn ($request) => ! array_key_exists('custom_headers', $request->data()));
    }

    public function test_failure_context_names_the_headers_without_their_values()
    {
        $this->response = Http::response(['data' => ['error' => 'Header refused']], 400);

        try {
            $this->sendRaw(function (Message $message) {
                $message->replyTo('customer-reply@example.com');
                $message->getHeaders()->addTextHeader('X-Account-Ref', 'secret-account-ref');
            });

            $this->fail('Expected the send to throw a Smtp2GoException.');
        } catch (Smtp2GoException $exception) {
            $context = $exception->context();
        }

        $this->assertSame(['Reply-To', 'X-Account-Ref'], $context['data']['custom_headers']);
        $this->assertStringNotContainsString('customer-reply@example.com', json_encode($context));
        $this->assertStringNotContainsString('secret-account-ref', json_encode($context));
    }

    protected function sendRaw(callable $callback): void
    {
        Mail::driver('smtp2go')->raw('Testing', function (Message $message) use ($callback) {
            $message->to('customer@example.com')->subject('test');
            $callback($message);
        });
    }

    protected function sendTaggedMailable(): void
    {
        if (! class_exists(Headers::class)) {
            $this->markTestSkipped('Mailable headers() needs Laravel 9.35 or later.');
        }

        Mail::mailer('smtp2go')->to('customer@example.com')->send(new class () extends Mailable {
            public function build()
            {
                return $this->subject('test')
                    ->html('<p>Hello</p>')
                    ->tag('welcome')
                    ->tag('onboarding')
                    ->metadata('user_id', '42');
            }

            public function headers(): Headers
            {
                return new Headers(
                    messageId: 'custom-id@example.com',
                    references: ['previous-id@example.com'],
                    text: ['X-Campaign-Id' => 'spring-sale'],
                );
            }
        });
    }

    protected function sentHeaders(): array
    {
        $request = Http::recorded()->first()[0];

        return $request['custom_headers'] ?? [];
    }
}
