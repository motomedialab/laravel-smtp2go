# Laravel SMTP2Go Mail Transport Driver

[![Latest Version on Packagist](https://img.shields.io/packagist/v/motomedialab/smtp2go.svg?style=flat-square)](https://packagist.org/packages/motomedialab/smtp2go)
[![GitHub Tests Action Status](https://img.shields.io/github/actions/workflow/status/motomedialab/smtp2go/run-tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/motomedialab/smtp2go/actions?query=workflow%3Arun-tests+branch%3Amain)
[![GitHub Code Style Action Status](https://img.shields.io/github/actions/workflow/status/motomedialab/smtp2go/code-style.yml?branch=main&label=code%20style&style=flat-square)](https://github.com/motomedialab/smtp2go/actions?query=workflow%3A"Fix+PHP+code+style+issues"+branch%3Amain)
[![Total Downloads](https://img.shields.io/packagist/dt/motomedialab/smtp2go.svg?style=flat-square)](https://packagist.org/packages/motomedialab/smtp2go)

Integrate SMTP2Go directly into your application using SMTP2Go's API

### Installation

```bash
composer require motomedialab/smtp2go
```

### Configuration

Within `config/mail.php`, add SMTP2Go into the `mailers` array:

```php
'smtp2go' => [
    'transport' => 'smtp2go',
    'api_key' => env('SMTP2GO_API_KEY'),
],
```

You need to set your SMTP2Go API Key within your environment file. If you don't yet have an API key, you can register one within your account, [here](https://app.smtp2go.com/sending/apikeys/).
You only need to grant this API Key Emails `/emails/send` API access.

```env
SMTP2GO_API_KEY=XXXXXXXX
```

### Usage

To use this as the main driver, i.e. all email will be routed via SMTP2Go by default, set
SMTP2Go to be the default mail driver in the environment file:

```env
MAIL_MAILER=smtp2go
```

If you want to use it on a case by case basis, you can call the driver directly, as below:

```php
Mail::driver('smtp2go')->send(...)
```

### Custom headers

Headers you set on a message are sent through SMTP2Go's
[`custom_headers`](https://support.smtp2go.com/hc/en-gb/articles/37256328109081-Custom-Headers)
API parameter. There's no SMTP2Go-specific syntax: use whichever Laravel or Symfony
API you already use.

From a mailable's `headers()` method:

```php
use Illuminate\Mail\Mailables\Headers;

public function headers(): Headers
{
    return new Headers(
        messageId: 'order-1234@example.com',
        references: ['previous-message@example.com'],
        text: [
            'X-Campaign-Id' => 'spring-sale',
            'List-Unsubscribe' => '<https://example.com/unsubscribe>',
        ],
    );
}
```

Or on the underlying Symfony message:

```php
Mail::driver('smtp2go')->raw('Hello', function (Message $message) {
    $message->to('customer@example.com')->replyTo('support@example.com');
    $message->getHeaders()->addTextHeader('X-Campaign-Id', 'spring-sale');
});
```

A `Message-ID` you set is delivered as-is, so replies thread against it; without
one, SMTP2Go assigns its own. Either way, `$sent->getMessageId()` (and the
`MessageSent` event) return SMTP2Go's `email_id`, not the `Message-ID` header,
because that's the identifier SMTP2Go's webhooks report.

A few things to know:

- **Header values are limited to 255 bytes.** SMTP2Go rejects the whole email if
  any value is longer, so a header over the limit is left out and a warning naming
  it is logged, and the email is still sent. The limit applies to the value as
  sent: non-ASCII text is encoded (`Café` becomes `=?utf-8?Q?Caf=C3=A9?=`), which
  can make it two to three times longer. A long `References` header is trimmed
  to fit instead: the thread's first message ID is kept, along with as many of
  the latest as fit.
- **Only the first `Reply-To` address is used.** SMTP2Go drops any others, so only
  the first is sent.
- **Some headers are never sent as custom headers.** The API sets `From`, `To`,
  `Cc` and `Subject` from fields of its own. SMTP2Go controls `Sender`,
  `Return-Path`, `MIME-Version`, `Content-Type` and `Content-Transfer-Encoding`.
  It also adds its own `Date` and signs the message it builds, so `Date`,
  `Received` and `DKIM-Signature` are left out. `Bcc` would reveal hidden
  recipients.
- **SMTP2Go's own guidance:** names of non-standard headers should begin with
  `X-`, and names containing `SMTP2GO` are reserved for its internal use.
  Leading and trailing whitespace is trimmed from values before sending.

#### Tags and metadata

Mailable `tag()` and `metadata()` values are **not sent by default**. Other
providers keep these for their own tracking, but SMTP2Go has no equivalent, so
they could only be sent as `X-Tag` and `X-Metadata-{key}` headers on the
delivered email, where any recipient can read them. To send them anyway, enable
the option on the mailer:

```php
'smtp2go' => [
    'transport' => 'smtp2go',
    'api_key' => env('SMTP2GO_API_KEY'),
    'send_tags_and_metadata' => true,
],
```

The option applies to the mailer it's set on, as does `api_key`, so you can run
several SMTP2Go mailers with different keys and settings. This only covers values
set with `tag()` and `metadata()`. A header you add yourself, even one named
`X-Tag`, is always sent.


That's it, you're good to go!
