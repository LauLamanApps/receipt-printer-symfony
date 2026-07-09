<?php

declare(strict_types=1);

namespace Tests\Unit\LauLamanApps\ReceiptPrinter\Symfony;

use LauLamanApps\ReceiptPrinter\Application\Printer;
use LauLamanApps\ReceiptPrinter\Symfony\LauLamanAppsReceiptPrinterBundle;
use LauLamanApps\ReceiptPrinter\Symfony\PrinterRegistry;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class PrinterConsumer
{
    public function __construct(public readonly Printer $kitchenPrinter)
    {
    }
}

final class LauLamanAppsReceiptPrinterBundleTest extends TestCase
{
    private function compileContainer(array $config, ?callable $configure = null): ContainerBuilder
    {
        $bundle = new LauLamanAppsReceiptPrinterBundle();

        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $container->setParameter('kernel.debug', false);

        $extension = $bundle->getContainerExtension();
        $container->registerExtension($extension);
        $container->loadFromExtension($extension->getAlias(), $config);
        $bundle->build($container);

        if ($configure !== null) {
            $configure($container);
        }

        $container->compile();

        return $container;
    }

    private static function defaultConfig(): array
    {
        return [
            'printers' => [
                'front_desk' => [
                    'model' => 'mC-Print2',
                    'paper' => 'small',
                    'transport' => ['type' => 'socket', 'host' => '127.0.0.1'],
                ],
                'kitchen' => [
                    'model' => 'mC-Print3',
                    'paper' => 'large',
                    'transport' => ['type' => 'cups', 'printer_name' => 'kitchen'],
                ],
            ],
        ];
    }

    #[Test]
    public function itRegistersThePrinterRegistry(): void
    {
        $container = $this->compileContainer(self::defaultConfig());

        $registry = $container->get('laulamanapps_receipt_printer.printer_registry');

        $this->assertInstanceOf(PrinterRegistry::class, $registry);
        $this->assertSame(['front_desk', 'kitchen'], $registry->getPrinterNames());
    }

    #[Test]
    public function itRegistersAPrinterServicePerConfiguredPrinter(): void
    {
        $container = $this->compileContainer(self::defaultConfig());

        $this->assertInstanceOf(Printer::class, $container->get('laulamanapps_receipt_printer.printer.front_desk'));
        $this->assertInstanceOf(Printer::class, $container->get('laulamanapps_receipt_printer.printer.kitchen'));
    }

    #[Test]
    public function itAliasesTheFirstPrinterAsDefaultWhenNoneIsConfigured(): void
    {
        $container = $this->compileContainer(self::defaultConfig());

        $this->assertSame(
            $container->get('laulamanapps_receipt_printer.printer.front_desk'),
            $container->get(Printer::class)
        );
    }

    #[Test]
    public function itAliasesTheConfiguredDefaultPrinter(): void
    {
        $container = $this->compileContainer(self::defaultConfig() + ['default_printer' => 'kitchen']);

        $this->assertSame(
            $container->get('laulamanapps_receipt_printer.printer.kitchen'),
            $container->get(Printer::class)
        );
    }

    #[Test]
    public function itAutowiresPrintersByArgumentName(): void
    {
        $container = $this->compileContainer(self::defaultConfig(), function (ContainerBuilder $container): void {
            $container->register('test.consumer', PrinterConsumer::class)
                ->setAutowired(true)
                ->setPublic(true);
        });

        $consumer = $container->get('test.consumer');

        $this->assertSame($container->get('laulamanapps_receipt_printer.printer.kitchen'), $consumer->kitchenPrinter);
    }

    #[Test]
    public function itThrowsForAnUnknownDefaultPrinter(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/Unknown default_printer "nope"/');

        $this->compileContainer(self::defaultConfig() + ['default_printer' => 'nope']);
    }

    #[Test]
    public function itAllowsAnEmptyPrinterConfiguration(): void
    {
        $container = $this->compileContainer([]);

        $registry = $container->get('laulamanapps_receipt_printer.printer_registry');

        $this->assertSame([], $registry->getPrinterNames());
        $this->assertFalse($container->has(Printer::class));
    }
}
