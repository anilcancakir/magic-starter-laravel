<?php

namespace AnilcanCakir\MagicStarter\Support;

use AnilcanCakir\MagicStarter\Enums\SupportConversationSource;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

/**
 * The one source of the validation rules for what a customer writes to support.
 *
 * Form requests and actions both validate the same fields; reading them from
 * here keeps a limit from drifting between the two.
 */
final class SupportRules
{
    /**
     * The width of the `topic` column; a topic a host adds to `support.topics` past it is refused.
     */
    public const TOPIC_MAX_LENGTH = 32;

    /**
     * The `client_context` keys a conversation keeps; any other key the app sends is dropped.
     *
     * @var list<string>
     */
    public const CLIENT_CONTEXT_KEYS = [
        'app_version',
        'build_number',
        'platform',
        'os_version',
        'locale',
        'timezone',
    ];

    /**
     * The longest `client_context` value, in characters.
     */
    public const CLIENT_CONTEXT_MAX_LENGTH = 120;

    /**
     * The topics a host gets when its published config predates `support.topics`.
     *
     * A published `support` block replaces the package's whole block (the
     * merge is shallow), so without this fallback every in-app conversation of
     * such a host would be refused as an invalid topic.
     *
     * @var list<string>
     */
    public const DEFAULT_TOPICS = [
        'billing',
        'technical',
        'account',
        'sales',
        'other',
    ];

    /**
     * The topics a conversation may be filed under.
     *
     * @return list<string>
     */
    public static function topics(): array
    {
        return array_values((array) config('magic-starter.support.topics', self::DEFAULT_TOPICS));
    }

    /**
     * Rules for a message body, capped at `support.message_max_length` characters.
     *
     * @param  bool  $required  false where the caller decides whether a body is needed: a message of files
     *                          alone has none
     * @return list<string>
     */
    public static function body(bool $required = true): array
    {
        return [
            $required ? 'required' : 'nullable',
            'string',
            'max:' . (int) config('magic-starter.support.message_max_length', 2000),
        ];
    }

    /**
     * Rules for a customer's message that may carry files instead of text:
     * the body is required only without `attachments`, with the attachment
     * rules beside it.
     *
     * @return array<string, list<mixed>>
     */
    public static function message(bool $attachments): array
    {
        if (! $attachments) {
            return [
                'body' => self::body(),
            ];
        }

        return [
            'body' => self::bodyBesideFiles(),
            ...SupportAttachmentRules::attachments(),
        ];
    }

    /**
     * Rules for the app's description of where the customer wrote from: each
     * allowlisted key an optional string of at most
     * {@see self::CLIENT_CONTEXT_MAX_LENGTH} characters.
     *
     * @return array<string, list<mixed>>
     */
    public static function clientContext(): array
    {
        $rules = [
            'client_context' => [
                'sometimes',
                'nullable',
                'array',
            ],
        ];

        foreach (self::CLIENT_CONTEXT_KEYS as $key) {
            $rules["client_context.{$key}"] = [
                'sometimes',
                'nullable',
                'string',
                'max:' . self::CLIENT_CONTEXT_MAX_LENGTH,
            ];
        }

        return $rules;
    }

    /**
     * Lets the page refs a signed-in customer's message carries through to the action, unchecked: they are
     * optional, so a malformed value is never a refusal, and {@see SupportPageContext} keeps what is valid.
     *
     * @return array<string, list<string>>
     */
    public static function pageContext(): array
    {
        return [
            'page_context' => [
                'sometimes',
                'nullable',
            ],
        ];
    }

    /**
     * Rules for the address a visitor's thread link is mailed to.
     *
     * @return list<string>
     */
    public static function email(): array
    {
        return [
            'required',
            'string',
            'email',
            'max:255',
        ];
    }

    /**
     * Rules for the optional name a visitor gives.
     *
     * @return list<string>
     */
    public static function name(): array
    {
        return [
            'nullable',
            'string',
            'max:255',
        ];
    }

    /**
     * Rules for opening a conversation: an optional subject (the opener derives
     * a missing one), body, a topic from `support.topics` no longer than its
     * column, and an optional source limited to the door's own.
     *
     * @param  list<SupportConversationSource>  $sources  The sources this door accepts.
     * @param  bool  $topicRequired  Whether the door demands a topic or, from a client older than the topic
     *                               picker, a subject. Contact sales is filed under `sales` either way, so its
     *                               topic is not even read.
     * @param  bool  $attachments  Whether the door takes `attachments`, which make the body optional.
     * @param  bool  $clientContext  Whether the door takes the app's `client_context`.
     * @param  bool  $pageContext  Whether the door takes `page_context`; the signed-in door only.
     * @return array<string, list<mixed>>
     */
    public static function conversation(
        array $sources,
        bool $topicRequired = false,
        bool $attachments = false,
        bool $clientContext = false,
        bool $pageContext = false,
    ): array {
        $topicPresence = $topicRequired
            ? [
                'exclude_if:source,' . SupportConversationSource::CONTACT_SALES->value,
                'required_without:subject',
            ]
            : [
                'sometimes',
            ];

        return [
            'subject' => [
                'nullable',
                'string',
                'max:255',
            ],
            'body' => $attachments ? self::bodyBesideFiles() : self::body(),
            'topic' => [
                ...$topicPresence,
                'nullable',
                'string',
                'max:' . self::TOPIC_MAX_LENGTH,
                Rule::in(self::topics()),
            ],
            'source' => [
                'sometimes',
                Rule::enum(SupportConversationSource::class)->only($sources),
            ],
            ...($attachments ? SupportAttachmentRules::attachments() : []),
            ...($clientContext ? self::clientContext() : []),
            ...($pageContext ? self::pageContext() : []),
        ];
    }

    /**
     * The sentences that answer a support refusal in place of the framework's, which name keys the form does
     * not show. A body that is `required` rather than `required_without` belongs to a door that takes no
     * files, so its sentence offers none. A rule that is not listed, or has no line by {@see self::packageKey()},
     * keeps the framework's sentence.
     *
     * @return array<string, string>
     */
    public static function messages(): array
    {
        $lines = [
            'topic.required_without' => 'topic',
            'topic.string' => 'topic',
            'topic.max' => 'topic_unavailable',
            'topic.in' => 'topic_unavailable',
            'body.required' => 'body_required',
            'body.required_without' => 'body_or_file_required',
            'body.string' => 'body_required',
            'body.max' => 'body_too_long',
            'attachments.array' => 'request',
            'attachments.max' => 'too_many_files',
            'attachments.*.uploaded' => 'file_not_uploaded',
            'attachments.*.file' => 'file_required',
            'attachments.*.mimes' => 'file_type',
            'attachments.*.extensions' => 'file_type',
            'attachments.*.max' => 'file_too_large',
            // Set by the client app, not typed by anyone, so there is no field to name.
            'source.' . Enum::class => 'request',
            'client_context.array' => 'request',
            'client_context.*.string' => 'request',
            'client_context.*.max' => 'request',
        ];
        $messages = [];

        foreach ($lines as $field => $line) {
            // The key ends in the rule's name, or in its class for a rule object.
            $key = self::packageKey($line, strtolower(class_basename(Str::afterLast($field, '.'))));

            if ($key !== null) {
                $messages[$field] = (string) __($key);
            }
        }

        return $messages;
    }

    /**
     * The key of the package's `support.validation` line for a refusal, or null where the framework's
     * `validation.{$rule}` should answer: the package has no line in the request's locale, and either the app
     * has its own sentence in that locale or the fallback locale has no line of the package's either.
     */
    public static function packageKey(string $line, string $rule): ?string
    {
        $key = "magic-starter::support.validation.{$line}";

        if (Lang::hasForLocale($key)) {
            return $key;
        }

        return ! Lang::hasForLocale("validation.{$rule}") && Lang::has($key) ? $key : null;
    }

    /**
     * A body that may be left out when files are sent, capped like any other.
     *
     * @return list<string>
     */
    private static function bodyBesideFiles(): array
    {
        return [
            'required_without:attachments',
            ...self::body(required: false),
        ];
    }
}
