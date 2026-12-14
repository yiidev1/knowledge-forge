<?php

declare(strict_types=1);

namespace App\Tests\Unit\Training;

use App\Agent\Domain\AgentIdentity;
use App\Agent\Web\Layout\TrainingPanelAsset;
use App\OrderTesting\Domain\Comparison\ComparisonSection;
use App\OrderTesting\Domain\Comparison\ComparisonStatus;
use App\OrderTesting\Domain\Comparison\FieldComparison;
use App\OrderTesting\Domain\Comparison\ItemComparison;
use App\OrderTesting\Domain\Comparison\NormalizedItem;
use App\OrderTesting\Domain\Comparison\NormalizedOrder;
use App\OrderTesting\Domain\Comparison\OrderComparison;
use App\OrderTesting\Application\Comparison\OrderNormalizer;
use App\OrderTesting\Domain\InitiatorType;
use App\OrderTesting\Domain\TestActorInterface;
use App\Training\Domain\TrainingOrderQuery;
use App\Training\Domain\TrainingProgress;
use App\Training\Domain\TrainingProgressFilter;
use App\Training\Web\ResultFindings;
use App\Training\Web\TrainingPanel;
use App\Training\Web\TrainingSurface;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/** The Agent and Trainee Panels' training pages: who gets them, what a status means, and what the result list says. */
final class TrainingPanelTest extends TestCase
{
    /** An agent and a trainee on their own mount — an administrator acting as one included, since the actor is the effective one. */
    public function testAgentsAndTraineesShareTheTrainingPagesAndStaffKeepTheirs(): void
    {
        self::assertTrue(TrainingPanel::applies(TrainingSurface::agent(), self::actor(InitiatorType::Trainee)));
        self::assertTrue(TrainingPanel::applies(TrainingSurface::agent(), self::actor(InitiatorType::Agent)));
        self::assertFalse(TrainingPanel::applies(TrainingSurface::agent(), self::actor(InitiatorType::Admin)));
        self::assertFalse(TrainingPanel::applies(TrainingSurface::agent(), self::actor(InitiatorType::Operation)));

        foreach (InitiatorType::cases() as $type) {
            self::assertFalse(TrainingPanel::applies(TrainingSurface::staff(), self::actor($type)), $type->value . ' on the staff pages');
        }
    }

    /** The look is loaded on the agent's training pages only; a trainee has no other page. The sidebar look is the trainee's. */
    public function testTheLookStaysOnTheTrainingPages(): void
    {
        $agent = new AgentIdentity(1, 'a', 'A', null, 'enable', 'agent');
        $trainee = new AgentIdentity(2, 't', 'T', null, 'enable', 'trainee');

        foreach (['agent.ai-training', 'agent.ai-training.testing-results', 'agent.ai-training.result', 'agent.ai-training.session'] as $route) {
            self::assertTrue(TrainingPanelAsset::appliesTo($agent, $route), $route);
            self::assertTrue(TrainingPanelAsset::appliesTo($trainee, $route), $route);
        }
        foreach (['agent.home', 'agent.chat.show', 'agent.rule-chat.index', 'agent.rule-chat.sources.rules', 'agent.practice-orders', ''] as $route) {
            self::assertFalse(TrainingPanelAsset::appliesTo($agent, $route), $route);
        }

        self::assertFalse(TrainingPanelAsset::appliesTo(null, 'agent.ai-training'));
        self::assertTrue(TrainingPanelAsset::isTrainee($trainee));
        self::assertFalse(TrainingPanelAsset::isTrainee($agent));
    }

    /** Each panel's page carries the name its own menu gives it. */
    public function testTheResultsPageIsNamedAsInTheReadersMenu(): void
    {
        self::assertSame('Testing Results', TrainingPanel::resultsTitle(self::actor(InitiatorType::Agent)));
        self::assertSame('My Training Results', TrainingPanel::resultsTitle(self::actor(InitiatorType::Trainee)));
    }

    /** The listing's own reading, in four words; a session that was only opened counts as nothing. */
    public function testAStatusIsTheListingsOwnReadingOfTheAttempts(): void
    {
        self::assertSame(TrainingProgress::NotStarted, TrainingProgress::ofState(null));
        self::assertSame(TrainingProgress::NotStarted, TrainingProgress::ofState(['stage' => 'READY', 'results' => 0, 'last' => null]));
        self::assertSame(TrainingProgress::InProgress, TrainingProgress::ofState(['stage' => 'IN_PROGRESS', 'results' => 2, 'last' => 'COMPLETED']));
        self::assertSame(TrainingProgress::InProgress, TrainingProgress::ofState(['stage' => 'AWAITING', 'results' => 0, 'last' => null]));
        self::assertSame(TrainingProgress::Completed, TrainingProgress::ofState(['stage' => null, 'results' => 1, 'last' => 'COMPLETED']));
        self::assertSame(TrainingProgress::Completed, TrainingProgress::ofState(['stage' => 'READY', 'results' => 1, 'last' => 'COMPLETED']));
        self::assertSame(TrainingProgress::Cancelled, TrainingProgress::ofState(['stage' => null, 'results' => 1, 'last' => 'CANCELLED']));
        self::assertSame(TrainingProgress::InProgress, TrainingProgress::fromRequest('in_progress'));
        self::assertNull(TrainingProgress::fromRequest('done'));
        self::assertNull(TrainingProgress::fromRequest(['in_progress']));
    }

    /** The status filter survives paging and the query string; the request alone never sets it. */
    public function testTheStatusFilterIsCarriedByTheQuery(): void
    {
        $query = TrainingOrderQuery::fromRequest(['training' => 'completed', 'type' => 'pickup'], new DateTimeZone('UTC'));
        self::assertNull($query->progress);
        self::assertSame(['source' => 'original', 'type' => 'pickup'], $query->toParams());

        $mine = $query->withProgress(new TrainingProgressFilter(TrainingProgress::Completed, ['TRAINEE'], 7))->withPage(3);
        self::assertSame(TrainingProgress::Completed, $mine->progress?->progress);
        self::assertSame(3, $mine->page);
        self::assertSame(['source' => 'original', 'type' => 'pickup', 'training' => 'completed'], $mine->toParams());
        self::assertNull($mine->withProgress(null)->progress);
    }

    /** One finding per missing or added product, one per wrong detail; reference rows are never findings. */
    public function testFindingsAreTheRowsThatCostSomething(): void
    {
        $same = static fn(string $label): FieldComparison => new FieldComparison($label, 'x', 'x', ComparisonStatus::Match);
        $found = ResultFindings::from(self::comparison([
            new ItemComparison(self::item('Lo Mein'), self::item('Lo Mein'), ComparisonStatus::Match, [$same('Quantity')]),
            // Only the price differs: the line scored as a match, so it is not a finding.
            new ItemComparison(self::item('Soup'), self::item('Soup'), ComparisonStatus::Different, [$same('Quantity'), new FieldComparison('Unit price', '3.00', '4.00', ComparisonStatus::Different)]),
            new ItemComparison(self::item('Egg Roll', '2.000'), self::item('Egg Roll', '1.000'), ComparisonStatus::Different, [
                new FieldComparison('Quantity', '2.000', '1.000', ComparisonStatus::Different),
                new FieldComparison('Options', 'Large', null, ComparisonStatus::MissingInDemo),
                new FieldComparison('Combinations', 'Size: Large', null, ComparisonStatus::MissingInDemo),
            ]),
            new ItemComparison(self::item('Fried Rice'), null, ComparisonStatus::MissingInDemo),
            new ItemComparison(null, self::item('Soda'), ComparisonStatus::ExtraInDemo),
        ], [
            new ComparisonSection('Customer', [new FieldComparison('Phone', '1', '2', ComparisonStatus::Different), new FieldComparison('Customer name', 'Dana', 'Dan', ComparisonStatus::Different)]),
            new ComparisonSection('Order', [$same('Order type'), new FieldComparison('Payment method', 'cash', 'credit card', ComparisonStatus::Different)]),
            new ComparisonSection('Delivery address', [
                new FieldComparison('City', null, 'Clifton', ComparisonStatus::ExtraInDemo),
                new FieldComparison('Unit', null, 'Apt 2', ComparisonStatus::ExtraInDemo),
                new FieldComparison('Destination', 'a', 'b', ComparisonStatus::Different),
            ]),
            new ComparisonSection('Totals', [new FieldComparison('Total', '10', '12', ComparisonStatus::Different)]),
        ]), true);

        self::assertSame([
            ['different', 'Egg Roll', 'Quantity', '2.000', '1.000'],
            ['different', 'Egg Roll', 'Combinations', 'Size: Large', null],
            ['missed', 'Fried Rice', null, '1.000', null],
            ['added', 'Soda', null, null, '1.000'],
            ['different', 'Customer name', null, 'Dana', 'Dan'],
            ['different', 'Payment method', null, 'cash', 'credit card'],
            ['different', 'Unit', null, null, 'Apt 2'],
        ], array_map(static fn(array $f): array => [$f['kind'], $f['what'], $f['field'], $f['expected'], $f['entered']], $found));
    }

    /** The earlier scoring (v1) counted Order details and Order items only, so nothing else is a finding there. */
    public function testEarlierResultsListOnlyWhatTheyWereScoredOn(): void
    {
        $found = ResultFindings::from(self::comparison([], [
            new ComparisonSection('Customer', [new FieldComparison('First name', 'Dana', 'Dan', ComparisonStatus::Different)]),
            new ComparisonSection('Order', [new FieldComparison('Payment method', 'cash', null, ComparisonStatus::MissingInDemo)]),
            new ComparisonSection('Delivery address', [new FieldComparison('Unit', null, 'Apt 2', ComparisonStatus::ExtraInDemo)]),
        ]), false);

        self::assertSame(['Payment method'], array_column($found, 'what'));
    }

    /**
     * @param list<ItemComparison> $items
     * @param list<ComparisonSection> $sections
     */
    private static function comparison(array $items, array $sections): OrderComparison
    {
        $order = (new OrderNormalizer())->normalize([]);
        self::assertInstanceOf(NormalizedOrder::class, $order);

        return new OrderComparison($order, $order, $sections, $items);
    }

    private static function item(string $name, string $quantity = '1.000'): NormalizedItem
    {
        return new NormalizedItem('[1]' . $name, null, 1, null, null, productName: $name, quantityText: $quantity);
    }

    private static function actor(InitiatorType $type): TestActorInterface
    {
        $actor = self::createStub(TestActorInterface::class);
        $actor->method('initiatorType')->willReturn($type);

        return $actor;
    }
}
