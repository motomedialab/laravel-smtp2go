<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class MailerConfigTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Config::set('mail.from', [
            'address' => 'test@test.com',
            'name' => 'Testing!',
        ]);

        Http::fake(fn () => Http::response([
            'data' => [
                'succeeded' => 1,
                'email_id' => '1abcde-fghij-2klmno',
            ],
        ]));
    }

    public function test_a_mailer_that_opts_out_of_tags_does_not_send_them_when_another_opts_in()
    {
        Config::set('mail.mailers.smtp2go', [
            'transport' => 'smtp2go',
            'api_key' => 'default_key',
            'send_tags_and_metadata' => true,
        ]);

        Config::set('mail.mailers.transactional', [
            'transport' => 'smtp2go',
            'api_key' => 'transactional_key',
            'send_tags_and_metadata' => false,
        ]);

        Mail::mailer('transactional')->to('customer@example.com')->send($this->taggedMailable());

        Http::assertSent(fn (Request $request) => ! array_key_exists('custom_headers', $request->data()));
    }

    public function test_a_mailer_with_another_name_can_opt_in_to_tags()
    {
        Config::set('mail.mailers.marketing', [
            'transport' => 'smtp2go',
            'api_key' => 'marketing_key',
            'send_tags_and_metadata' => true,
        ]);

        Mail::mailer('marketing')->to('customer@example.com')->send($this->taggedMailable());

        Http::assertSent(fn (Request $request) => in_array(
            ['header' => 'X-Tag', 'value' => 'welcome'],
            $request['custom_headers'] ?? [],
            true
        ));
    }

    public function test_the_api_key_comes_from_the_sending_mailer()
    {
        Config::set('mail.mailers.smtp2go', [
            'transport' => 'smtp2go',
            'api_key' => 'default_key',
        ]);

        Config::set('mail.mailers.transactional', [
            'transport' => 'smtp2go',
            'api_key' => 'transactional_key',
        ]);

        Mail::mailer('transactional')->to('customer@example.com')->send($this->taggedMailable());

        Http::assertSent(fn (Request $request) => $request->hasHeader('X-Smtp2go-Api-Key', 'transactional_key'));
    }

    public function test_an_on_demand_mailer_uses_its_own_config()
    {
        if (! method_exists(Mail::getFacadeRoot(), 'build')) {
            $this->markTestSkipped('On-demand mailers need a newer Laravel version.');
        }

        Config::set('mail.mailers.smtp2go', [
            'transport' => 'smtp2go',
            'api_key' => 'default_key',
            'send_tags_and_metadata' => true,
        ]);

        Mail::build([
            'transport' => 'smtp2go',
            'api_key' => 'on_demand_key',
        ])->to('customer@example.com')->send($this->taggedMailable());

        Http::assertSent(fn (Request $request) => $request->hasHeader('X-Smtp2go-Api-Key', 'on_demand_key')
            && ! array_key_exists('custom_headers', $request->data()));
    }

    protected function taggedMailable(): Mailable
    {
        return new class () extends Mailable {
            public function build()
            {
                return $this->from('test@test.com')
                    ->subject('test')
                    ->html('<p>Hello</p>')
                    ->tag('welcome')
                    ->metadata('user_id', '42');
            }
        };
    }
}
