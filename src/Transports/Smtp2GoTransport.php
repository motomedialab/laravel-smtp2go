<?php

namespace Motomedialab\Smtp2Go\Transports;

use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Motomedialab\Smtp2Go\Exceptions\Smtp2GoException;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Header\MetadataHeader;
use Symfony\Component\Mailer\Header\TagHeader;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Header\HeaderInterface;
use Symfony\Component\Mime\Header\MailboxListHeader;
use Symfony\Component\Mime\MessageConverter;
use Symfony\Component\Mime\Part\DataPart;

class Smtp2GoTransport extends AbstractTransport
{
    protected array $config;

    protected string $endpoint = 'https://api.smtp2go.com/v3/email/send';

    /**
     * Headers that are never forwarded as custom headers, in lower case.
     *
     * The API carries the addressing and subject in fields of its own, so
     * repeating them as headers would conflict, and a Bcc header would expose
     * hidden recipients. SMTP2Go owns the envelope (Sender, Return-Path) and
     * builds the MIME structure itself, refusing the last three outright.
     */
    protected array $excludedHeaders = [
        'from',
        'to',
        'cc',
        'bcc',
        'subject',
        'sender',
        'return-path',
        'mime-version',
        'content-type',
        'content-transfer-encoding',
    ];

    /**
     * The longest custom header value the API accepts, in bytes.
     *
     * SMTP2Go rejects the whole send with a 400 when any value is longer, so a
     * header over the limit is left out (and a warning logged) rather than
     * failing an otherwise valid email.
     */
    protected int $maxHeaderValueBytes = 255;

    public function __construct(?EventDispatcherInterface $dispatcher = null, ?LoggerInterface $logger = null)
    {
        parent::__construct($dispatcher, $logger);

        $this->config = config('mail.mailers.smtp2go', []);
    }

    public function __toString(): string
    {
        return 'smtp2go';
    }

    protected function doSend(SentMessage $message): void
    {
        // retrieve our original email
        $email = MessageConverter::toEmail($message->getOriginalMessage());

        // build our data to send to the API.
        $data = collect([
            'to' => $this->sanitiseAddresses($email->getTo())->all(),
            'cc' => $this->sanitiseAddresses($email->getCc())->all(),
            'bcc' => $this->sanitiseAddresses($email->getBcc())->all(),
            'sender' => $this->sanitiseAddresses($email->getFrom())->first(),
            'subject' => $email->getSubject(),
            'html_body' => $email->getHtmlBody(),
            'text_body' => $email->getTextBody(),
            'custom_headers' => $this->customHeaders($email),
            'attachments' => collect($email->getAttachments())->map(fn (DataPart $attachment) => [
                'filename' => $attachment->getFilename(),
                'fileblob' => $attachment->bodyToString(),
                'mimetype' => $attachment->getMediaType(),
            ])->all(),
        ])->filter()->all();

        $response = Http::timeout(60)
            ->withHeaders(['X-Smtp2go-Api-Key' => (string) config('mail.mailers.smtp2go.api_key')])
            ->post($this->endpoint, $data);

        if (! $response->successful() || $response->json('data.succeeded') < 1) {
            throw Smtp2GoException::make('Failed to send via '.$this.' transport', $response->status())
                ->setContext([
                    'status' => $response->status(),
                    'data' => $this->summarisePayload($data),
                    'error' => $response->json(),
                ]);
        }

        $this->recordMessageId($message, $response->json('data.email_id'));
    }

    /**
     * Record the identifier SMTP2Go assigned to the sent message.
     *
     * This is the value SMTP2Go echoes back on its delivery webhooks, so it is
     * the only way to tie a webhook event to the send that produced it. Storing
     * it on the SentMessage follows the Symfony convention and surfaces it on
     * Laravel's MessageSent event via $event->sent->getMessageId().
     */
    protected function recordMessageId(SentMessage $message, mixed $emailId): void
    {
        if (is_string($emailId) && $emailId !== '') {
            $message->setMessageId($emailId);
        }
    }

    /**
     * Build the API's custom_headers list from the headers set on the email.
     *
     * Every header on the message is forwarded apart from the excluded ones,
     * so whatever was set (Reply-To, Laravel's Mailable headers, or headers
     * added to the Symfony message) reaches the recipient. Mailable tags and
     * metadata are only forwarded when enabled: see sendsTagsAndMetadata().
     * Values use Symfony's rendering, so addresses are formatted
     * and non-ASCII text is encoded. They are unfolded onto one line and
     * trimmed, because SMTP2Go asks for no surrounding whitespace.
     *
     * Values must be 1 to 255 bytes: empty ones are skipped, and longer ones
     * are left out with a warning (see $maxHeaderValueBytes).
     *
     * @return array<int, array{header: string, value: string}>
     */
    protected function customHeaders(Email $email): array
    {
        // all() yields keyed by name, so drop the keys to keep repeated headers
        return collect(iterator_to_array($email->getHeaders()->all(), false))
            ->reject(fn (HeaderInterface $header): bool => in_array(
                strtolower($header->getName()),
                $this->excludedHeaders,
                true
            ))
            ->reject(fn (HeaderInterface $header): bool => ! $this->sendsTagsAndMetadata()
                && ($header instanceof TagHeader || $header instanceof MetadataHeader))
            ->map(fn (HeaderInterface $header): array => [
                'header' => $header->getName(),
                'value' => trim(preg_replace('/\r\n(?=[ \t])/', '', $this->headerForApi($header)->getBodyAsString())),
            ])
            ->filter(fn (array $header): bool => $header['value'] !== '')
            ->filter(fn (array $header): bool => $this->fitsValueLimit($header))
            ->values()
            ->all();
    }

    /**
     * Whether Mailable tags and metadata are sent as X-Tag / X-Metadata-*
     * headers, set by the mailer's send_tags_and_metadata option.
     *
     * Off by default: other providers consume these privately for tracking,
     * but SMTP2Go has no equivalent, so they could only be sent as headers
     * on the delivered email, where any recipient can read them. Only the
     * headers Laravel's tag() and metadata() create are affected; an X-Tag
     * header added by hand is sent like any other.
     */
    protected function sendsTagsAndMetadata(): bool
    {
        return (bool) ($this->config['send_tags_and_metadata'] ?? false);
    }

    /**
     * Adapt a header to what SMTP2Go will actually deliver.
     *
     * SMTP2Go keeps only the first Reply-To address and silently drops the
     * rest, so only the first is sent. That matches what arrives, and stops a
     * long list from breaking the value limit for addresses that would be
     * dropped anyway.
     */
    protected function headerForApi(HeaderInterface $header): HeaderInterface
    {
        if ($header instanceof MailboxListHeader
            && strtolower($header->getName()) === 'reply-to'
            && count($header->getAddresses()) > 1) {
            return new MailboxListHeader($header->getName(), [$header->getAddresses()[0]]);
        }

        return $header;
    }

    /**
     * Whether a header value is within the API's length limit, logging a
     * warning for any that isn't. The value is not logged, as it can hold
     * personal data.
     *
     * @param  array{header: string, value: string}  $header
     */
    protected function fitsValueLimit(array $header): bool
    {
        $bytes = strlen($header['value']);

        if ($bytes <= $this->maxHeaderValueBytes) {
            return true;
        }

        $this->getLogger()->warning(sprintf(
            'The "%s" header was not sent via %s: its value is %d bytes, over the API limit of %d.',
            $header['header'],
            $this,
            $bytes,
            $this->maxHeaderValueBytes
        ), [
            'header' => $header['header'],
            'bytes' => $bytes,
        ]);

        return false;
    }

    /**
     * Summarise the payload for the exception context of a failed send.
     *
     * Laravel merges an exception's context into its log entry, so this is an
     * allowlist of metadata that helps diagnose a failure without writing the
     * message content, recipient addresses or attachment data to the logs.
     */
    protected function summarisePayload(array $data): array
    {
        return [
            'sender' => $data['sender'] ?? null,
            'subject' => $data['subject'] ?? null,
            'recipients' => [
                'to' => count($data['to'] ?? []),
                'cc' => count($data['cc'] ?? []),
                'bcc' => count($data['bcc'] ?? []),
            ],
            // names only: values such as Reply-To can hold addresses
            'custom_headers' => array_column($data['custom_headers'] ?? [], 'header'),
            'attachments' => array_map(fn (array $attachment): array => [
                'filename' => $attachment['filename'],
                'mimetype' => $attachment['mimetype'],
                'size' => strlen(base64_decode($attachment['fileblob'])),
            ], $data['attachments'] ?? []),
        ];
    }

    /**
     * Sanitise addresses to meet the API format.
     */
    protected function sanitiseAddresses(...$addresses): Collection
    {
        return collect(Arr::flatten($addresses))->filter()
            ->map(fn (Address $address): string => $address->getName() ? sprintf(
                '%s <%s>',
                Str::of($address->getName())->replace(['<', '>'], ['\<', '\>']),
                $address->getAddress()
            ) : $address->getAddress());
    }
}
