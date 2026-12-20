<?php

declare(strict_types=1);

namespace Tests\Unit\LauLamanApps\ReceiptPrinter\Symfony;

use LauLamanApps\ReceiptPrinter\Application\Printer;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Queue\InMemoryPrintJobQueue;
use LauLamanApps\ReceiptPrinter\Domain\ReceiptBuilder;
use LauLamanApps\ReceiptPrinter\StarMicronics\Driver\PrinterDriverFactory;
use LauLamanApps\ReceiptPrinter\Symfony\PrinterRegistry;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PrinterRegistryTest extends TestCase
{
    private function registry(array $printers, ?string $default = null): PrinterRegistry
    {
        return new PrinterRegistry(
            [(new PrinterDriverFactory())->create()],
            $printers,
            $default
        );
    }

    private static function socketPrinter(string $model = 'mC-Print2', string $paper = 'small'): array
    {
        return [
            'model' => $model,
            'paper' => $paper,
            'transport' => ['type' => 'socket', 'host' => '127.0.0.1', 'port' => 9100],
        ];
    }

    #[Test]
    public function itBuildsASocketPrinter(): void
    {
        $registry = $this->registry(['front_desk' => self::socketPrinter()]);

        $this->assertInstanceOf(Printer::class, $registry->get('front_desk'));
    }

    #[Test]
    public function itCachesPrinterInstances(): void
    {
        $registry = $this->registry(['front_desk' => self::socketPrinter()]);

        $this->assertSame($registry->get('front_desk'), $registry->get('front_desk'));
    }

    #[Test]
    public function itBuildsPrintersForEveryTransportType(): void
    {
        $registry = $this->registry([
            'socket' => self::socketPrinter(),
            'usb' => ['model' => 'mC-Print2', 'paper' => 'small', 'transport' => ['type' => 'usb', 'device' => '/dev/usb/lp0']],
            'cups' => ['model' => 'mC-Print3', 'paper' => 'large', 'transport' => ['type' => 'cups', 'printer_name' => 'front']],
            'bluetooth' => ['model' => 'mC-Print3', 'paper' => 'small', 'transport' => ['type' => 'bluetooth', 'address' => 'AA:BB', 'channel' => 2]],
            'ipp' => ['model' => 'TSP650 II', 'paper' => 'large', 'transport' => ['type' => 'ipp', 'serial' => '1234']],
        ]);

        foreach ($registry->getPrinterNames() as $name) {
            $this->assertInstanceOf(Printer::class, $registry->get($name), "printer: {$name}");
        }
    }

    #[Test]
    public function itReturnsTheConfiguredDefaultPrinter(): void
    {
        $registry = $this->registry(
            ['a' => self::socketPrinter(), 'b' => self::socketPrinter()],
            'b'
        );

        $this->assertSame($registry->get('b'), $registry->getDefault());
    }

    #[Test]
    public function itFallsBackToTheFirstPrinterAsDefault(): void
    {
        $registry = $this->registry(['a' => self::socketPrinter(), 'b' => self::socketPrinter()]);

        $this->assertSame($registry->get('a'), $registry->getDefault());
    }

    #[Test]
    public function itKnowsWhichPrintersExist(): void
    {
        $registry = $this->registry(['a' => self::socketPrinter()]);

        $this->assertTrue($registry->has('a'));
        $this->assertFalse($registry->has('b'));
        $this->assertSame(['a'], $registry->getPrinterNames());
    }

    #[Test]
    public function itThrowsForAnUnknownPrinter(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/Unknown printer "nope"/');

        $this->registry(['a' => self::socketPrinter()])->get('nope');
    }

    #[Test]
    public function itThrowsWhenNoPrintersAreConfigured(): void
    {
        $this->expectException(\LogicException::class);

        $this->registry([])->getDefault();
    }

    #[Test]
    public function itThrowsWhenARequiredTransportOptionIsMissing(): void
    {
        $registry = $this->registry([
            'broken' => ['model' => 'mC-Print2', 'paper' => 'small', 'transport' => ['type' => 'socket']],
        ]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/"host" is required/');

        $registry->get('broken');
    }

    #[Test]
    public function itQueuesReceiptsForACloudPrntPrinter(): void
    {
        $queue = new InMemoryPrintJobQueue();
        $registry = new PrinterRegistry(
            [(new PrinterDriverFactory())->create()],
            ['cloud' => self::cloudPrntPrinter()],
            cloudPrntQueue: $queue
        );

        $registry->get('cloud')->print(ReceiptBuilder::create()->text('Hi')->build());

        $this->assertStringContainsString('Hi', (string) $queue->peek('00:11:62:aa:bb:cc')?->payload);
    }

    #[Test]
    public function itThrowsForACloudPrntPrinterWithoutAQueue(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/no CloudPRNT job queue/');

        $this->registry(['cloud' => self::cloudPrntPrinter()])->get('cloud');
    }

    private static function cloudPrntPrinter(): array
    {
        return [
            'model' => 'mC-Print2',
            'paper' => 'small',
            'transport' => ['type' => 'cloudprnt', 'mac' => '00:11:62:aa:bb:cc'],
        ];
    }

    #[Test]
    public function itThrowsForAnUnknownPaperWidth(): void
    {
        $registry = $this->registry(['a' => self::socketPrinter(paper: 'a4')]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/Unknown paper width/');

        $registry->get('a');
    }

    #[Test]
    public function itNamesTheKnownModelsForAnUnknownModel(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown printer model "nope". Models of the installed drivers: mC-Print2, mC-Print3, TSP650 II.');

        $this->registry(['a' => ['model' => 'nope'] + self::socketPrinter()])->get('a');
    }
}
