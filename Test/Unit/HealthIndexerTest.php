<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\Health\IndexerHealth;
use Magento\Framework\Indexer\IndexerInterface;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\Framework\Indexer\StateInterface as IndexerState;
use Magento\Framework\Mview\View\ChangelogInterface;
use Magento\Framework\Mview\View\StateInterface as ViewState;
use Magento\Framework\Mview\ViewInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class HealthIndexerTest extends TestCase
{
    public function testValidIndexerCanHavePendingScheduledChanges(): void
    {
        $changelog = $this->createStub(ChangelogInterface::class);
        $changelog->method('getVersion')->willReturn(391);
        $view = $this->scheduledView($changelog);

        [$indexer, $backlog] = $this->probe($view, IndexerState::STATUS_VALID)->execute('inventory', 'MSI inventory');

        self::assertSame('indexer.inventory', $indexer['code']);
        self::assertSame('ok', $indexer['status']);
        self::assertSame('review', $backlog['status']);
        self::assertStringContainsString('380', $backlog['evidence']);
        self::assertStringContainsString('391', $backlog['evidence']);
        self::assertStringContainsString('await processing', $backlog['evidence']);
    }

    public function testCleanedChangelogCanHaveANewerAppliedVersion(): void
    {
        $changelog = $this->createStub(ChangelogInterface::class);
        $changelog->method('getVersion')->willReturn(0);
        $view = $this->scheduledView($changelog);

        [, $backlog] = $this->probe($view, IndexerState::STATUS_VALID)->execute('inventory', 'MSI inventory');

        self::assertSame('ok', $backlog['status']);
        self::assertStringContainsString('No newer changelog version', $backlog['evidence']);
    }

    public function testUpdateOnSaveSkipsTheScheduledChangelog(): void
    {
        $state = $this->createStub(ViewState::class);
        $state->method('getMode')->willReturn(ViewState::MODE_DISABLED);
        $view = $this->createMock(ViewInterface::class);
        $view->method('getState')->willReturn($state);
        $view->expects(self::never())->method('getChangelog');

        [$indexer, $backlog] = $this->probe($view, IndexerState::STATUS_INVALID)->execute('inventory', 'MSI inventory');

        self::assertSame('review', $indexer['status']);
        self::assertSame('ok', $backlog['status']);
        self::assertStringContainsString('runs on save', $backlog['evidence']);
    }

    public function testUnreadableChangelogLeavesIndexerEvidenceIntact(): void
    {
        $changelog = $this->createStub(ChangelogInterface::class);
        $changelog->method('getVersion')->willThrowException(new RuntimeException('Internal table detail'));
        $view = $this->scheduledView($changelog);

        [$indexer, $backlog] = $this->probe($view, IndexerState::STATUS_VALID)->execute('inventory', 'MSI inventory');

        self::assertSame('ok', $indexer['status']);
        self::assertSame('unknown', $backlog['status']);
        self::assertStringNotContainsString('Internal table detail', $backlog['evidence']);
    }

    private function scheduledView(ChangelogInterface $changelog): ViewInterface
    {
        $state = $this->createStub(ViewState::class);
        $state->method('getMode')->willReturn(ViewState::MODE_ENABLED);
        $state->method('getStatus')->willReturn(ViewState::STATUS_IDLE);
        $state->method('getVersionId')->willReturn('380');
        $view = $this->createStub(ViewInterface::class);
        $view->method('getState')->willReturn($state);
        $view->method('getChangelog')->willReturn($changelog);

        return $view;
    }

    private function probe(ViewInterface $view, string $status): IndexerHealth
    {
        $indexer = $this->createStub(IndexerInterface::class);
        $indexer->method('getStatus')->willReturn($status);
        $indexer->method('getView')->willReturn($view);
        $registry = $this->createMock(IndexerRegistry::class);
        $registry->expects(self::atLeastOnce())->method('get')->with('inventory')->willReturn($indexer);

        return new IndexerHealth($registry);
    }
}
