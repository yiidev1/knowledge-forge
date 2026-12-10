<?php

declare(strict_types=1);

namespace App\Tests\Unit\Training;

use App\Training\Application\Prompt\CustomerFacts;
use App\Training\Application\Prompt\CustomerPrompt;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

use function copy;
use function file_get_contents;
use function file_put_contents;
use function is_dir;
use function mkdir;
use function rmdir;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

/**
 * The AI customer's instructions are each voice provider's OWN files (src/Training/Prompts/Customer/{openai,gemini}):
 * each loads only its own, both get the same order facts, and a change to one provider's file leaves the other's text
 * exactly as it was.
 */
final class CustomerPromptTest extends TestCase
{
    private const SCENARIO = [
        'version' => 2,
        'orderType' => 'pickup',
        'name' => 'Riley Park',
        'phone' => '516-555-0199',
        'address' => null,
        'payment' => 'cash',
        'note' => null,
        'items' => [['qty' => 2, 'name' => 'Egg Roll', 'details' => []]],
    ];

    private ?string $copy = null;

    protected function tearDown(): void
    {
        if ($this->copy !== null) {
            self::remove($this->copy);
        }
    }

    public function testEachProviderGetsItsOwnTextWithTheSameOrderFacts(): void
    {
        $prompts = new CustomerPrompt();
        $openai = $prompts->system(CustomerPrompt::OPENAI, self::SCENARIO);
        $gemini = $prompts->system(CustomerPrompt::GEMINI, self::SCENARIO);
        $facts = CustomerFacts::block(self::SCENARIO);

        self::assertStringContainsString($facts, $openai);
        self::assertStringContainsString($facts, $gemini);
        self::assertStringNotContainsString(CustomerPrompt::FACTS_PLACEHOLDER, $openai . $gemini);
        // The editors' comment never reaches a model.
        self::assertStringNotContainsString('<!--', $openai . $gemini);
        self::assertStringStartsWith('# 1. Who you are', $openai);
        self::assertStringStartsWith('# 1. Who you are', $gemini);
        // Gemini's own section: phone-system notes and the read-back check. Not in OpenAI's.
        self::assertStringContainsString('# 8. Notes from the phone system', $gemini);
        self::assertStringContainsString('check_read_back', $gemini);
        self::assertStringNotContainsString('check_read_back', $openai);
        self::assertStringNotContainsString('[Phone system:', $openai);
    }

    public function testVersionsAndEndCallDescriptionsAreThePerProviderOnes(): void
    {
        $prompts = new CustomerPrompt();

        self::assertMatchesRegularExpression('/^openai-customer-\d{4}-\d{2}-\d{2}\.\d+$/', $prompts->version(CustomerPrompt::OPENAI));
        self::assertMatchesRegularExpression('/^gemini-customer-\d{4}-\d{2}-\d{2}\.\d+$/', $prompts->version(CustomerPrompt::GEMINI));

        foreach ([CustomerPrompt::OPENAI, CustomerPrompt::GEMINI] as $provider) {
            $description = $prompts->endCallDescription($provider);
            self::assertStringStartsWith('Hang up the phone.', $description);
            self::assertStringNotContainsString('<!--', $description);
        }
    }

    /** A change to OpenAI's file changes nothing for Gemini — and the other way round. */
    public function testEditingOneProviderLeavesTheOtherUntouched(): void
    {
        $shipped = new CustomerPrompt();
        $openaiBefore = $shipped->system(CustomerPrompt::OPENAI, self::SCENARIO);
        $geminiBefore = $shipped->system(CustomerPrompt::GEMINI, self::SCENARIO);

        $dir = $this->copyOfThePrompts();
        file_put_contents($dir . '/openai/system.md', file_get_contents($dir . '/openai/system.md') . "\n- TEST: an OpenAI-only rule.\n");
        $edited = new CustomerPrompt($dir);

        self::assertStringContainsString('TEST: an OpenAI-only rule.', $edited->system(CustomerPrompt::OPENAI, self::SCENARIO));
        self::assertSame($geminiBefore, $edited->system(CustomerPrompt::GEMINI, self::SCENARIO));

        file_put_contents($dir . '/gemini/system.md', file_get_contents($dir . '/gemini/system.md') . "\n- TEST: a Gemini-only rule.\n");
        self::assertStringContainsString('TEST: a Gemini-only rule.', $edited->system(CustomerPrompt::GEMINI, self::SCENARIO));
        self::assertStringNotContainsString('TEST: a Gemini-only rule.', $edited->system(CustomerPrompt::OPENAI, self::SCENARIO));
        // The shipped files themselves were not touched.
        self::assertSame($openaiBefore, $shipped->system(CustomerPrompt::OPENAI, self::SCENARIO));
    }

    /** A missing or broken file stops the call with a clear error; never the other provider's text instead. */
    public function testAFileThatCannotBeUsedIsAnErrorNotAFallback(): void
    {
        $dir = $this->copyOfThePrompts();
        unlink($dir . '/gemini/system.md');
        $prompts = new CustomerPrompt($dir);

        try {
            $prompts->system(CustomerPrompt::GEMINI, self::SCENARIO);
            self::fail('A missing Gemini file must not fall back to anything.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Google Gemini', $e->getMessage());
        }
        self::assertStringContainsString('# 1. Who you are', $prompts->system(CustomerPrompt::OPENAI, self::SCENARIO), 'OpenAI is unaffected');

        file_put_contents($dir . '/openai/system.md', "# 1. Who you are\nNo order facts here.\n");
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('{{ORDER_FACTS}} exactly once');
        $prompts->system(CustomerPrompt::OPENAI, self::SCENARIO);
    }

    public function testOnlyTheKnownProvidersHaveInstructions(): void
    {
        $this->expectException(RuntimeException::class);
        (new CustomerPrompt())->system('../openai', self::SCENARIO);
    }

    private function copyOfThePrompts(): string
    {
        $this->copy = sys_get_temp_dir() . '/kf-prompts-' . uniqid('', true);

        foreach (['openai', 'gemini'] as $provider) {
            mkdir($this->copy . '/' . $provider, 0700, true);
            foreach (['system.md', 'end_call.md'] as $file) {
                copy(CustomerPrompt::DIRECTORY . '/' . $provider . '/' . $file, $this->copy . '/' . $provider . '/' . $file);
            }
        }

        return $this->copy;
    }

    private static function remove(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }
}
