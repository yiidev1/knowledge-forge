<?php

declare(strict_types=1);

namespace App\Training\Application\Prompt;

use RuntimeException;

use function file_get_contents;
use function in_array;
use function is_file;
use function is_readable;
use function is_string;
use function preg_match;
use function preg_replace;
use function sprintf;
use function str_replace;
use function substr_count;
use function trim;

/**
 * The AI customer's instructions — one set of plain-text FILES per voice provider, so each can be tuned on its own:
 *
 *     src/Training/Prompts/Customer/openai/system.md     the OpenAI customer (gpt-realtime)
 *     src/Training/Prompts/Customer/openai/end_call.md   its end_call tool description
 *     src/Training/Prompts/Customer/gemini/system.md     the Google Gemini Live customer
 *     src/Training/Prompts/Customer/gemini/end_call.md   its end_call tool description
 *
 * A provider only ever reads its own folder: changing the Gemini file cannot change what OpenAI is told, and the
 * other way round. What both share is the DATA — the order facts, built once by {@see CustomerFacts} and put in
 * place of `{{ORDER_FACTS}}` (which must appear exactly once in a `system.md`).
 *
 * A file may start with an HTML comment (`<!-- … -->`) for the people editing it; it is removed before the text is
 * sent, so it costs no tokens. Its `Version:` line names the text; the version is saved with every call
 * (`state_json.prompts`), so a result can be traced to the instructions it was produced with.
 *
 * A file that cannot be read, is empty or has no single placeholder stops the call with a clear error — never a
 * silent fallback to the other provider's text.
 */
final readonly class CustomerPrompt
{
    public const OPENAI = 'openai';
    public const GEMINI = 'gemini';
    public const FACTS_PLACEHOLDER = '{{ORDER_FACTS}}';
    public const DIRECTORY = __DIR__ . '/../../Prompts/Customer';

    public function __construct(private string $directory = self::DIRECTORY) {}

    /**
     * The provider's system instructions, with this scenario's order facts in place.
     *
     * @param array<string, mixed> $scenario a version 2 scenario
     */
    public function system(string $provider, array $scenario): string
    {
        $template = $this->body($provider, 'system.md');

        if (substr_count($template, self::FACTS_PLACEHOLDER) !== 1) {
            throw new RuntimeException(sprintf('The AI customer instructions for %s must contain %s exactly once.', self::label($provider), self::FACTS_PLACEHOLDER));
        }

        return str_replace(self::FACTS_PLACEHOLDER, CustomerFacts::block($scenario), $template);
    }

    /** The provider's description of the `end_call` tool. */
    public function endCallDescription(string $provider): string
    {
        return $this->body($provider, 'end_call.md');
    }

    /**
     * What the customer is told when it asks to hang up before the employee has submitted the Practice Order: the
     * call goes on (the application never lets the AI end an order call that has not been placed).
     */
    public function endCallRefused(string $provider): string
    {
        return $this->body($provider, 'end_call_refused.md');
    }

    /** The provider's description of the `wait_for_typing` tool (a delivery address given in parts). */
    public function waitForTypingDescription(string $provider): string
    {
        return $this->body($provider, 'wait_for_typing.md');
    }

    /** The `Version:` its `system.md` declares (in the leading comment); saved with every call. */
    public function version(string $provider): string
    {
        return preg_match('/\A\s*<!--.*?\bVersion:\s*([A-Za-z0-9._-]+)/s', $this->raw($provider, 'system.md'), $m) === 1
            ? $m[1]
            : $provider . '-customer-unversioned';
    }

    private function body(string $provider, string $file): string
    {
        $text = trim((string) preg_replace('/\A\s*<!--.*?-->/s', '', $this->raw($provider, $file)));

        if ($text === '') {
            throw new RuntimeException(sprintf('The AI customer instructions for %s are empty (%s).', self::label($provider), $file));
        }

        return $text;
    }

    private function raw(string $provider, string $file): string
    {
        if (!in_array($provider, [self::OPENAI, self::GEMINI], true)) {
            throw new RuntimeException('There are no AI customer instructions for this provider.');
        }

        $path = $this->directory . '/' . $provider . '/' . $file;
        $text = is_file($path) && is_readable($path) ? file_get_contents($path) : false;

        if (!is_string($text)) {
            throw new RuntimeException(sprintf('The AI customer instructions for %s could not be read (%s).', self::label($provider), $file));
        }

        return $text;
    }

    private static function label(string $provider): string
    {
        return $provider === self::GEMINI ? 'Google Gemini' : 'OpenAI';
    }
}
