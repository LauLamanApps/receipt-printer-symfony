<?php

declare(strict_types=1);

namespace Tests\Unit\LauLamanApps\ReceiptPrinter\Symfony;

use LauLamanApps\ReceiptPrinter\Application\Printer;
use LauLamanApps\ReceiptPrinter\Domain\Contract\ImageFetcherInterface;
use LauLamanApps\ReceiptPrinter\Domain\Contract\PrinterTransportInterface;
use LauLamanApps\ReceiptPrinter\Domain\Enum\PaperWidth;
use LauLamanApps\ReceiptPrinter\Domain\ReceiptBuilder;
use LauLamanApps\ReceiptPrinter\StarMicronics\PrinterModel;
use LauLamanApps\ReceiptPrinter\StarMicronics\PrinterSettingsFactory;
use LauLamanApps\ReceiptPrinter\Symfony\LauLamanAppsReceiptPrinterBundle;
use LauLamanApps\ReceiptPrinter\Symfony\PrinterRegistry;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class OwnImageFetcher implements ImageFetcherInterface
{
    public function fetch(string $url): string
    {
        throw new \RuntimeException('own fetcher');
    }
}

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

    #[Test]
    public function imageUrlsAreDisabledByDefault(): void
    {
        $container = $this->compileContainer(self::defaultConfig(), self::exposeDriver(...));

        $this->expectExceptionMessage('is not enabled');
        $this->encodeImageUrl($container);
    }

    #[Test]
    public function itEnablesImageUrls(): void
    {
        $container = $this->compileContainer(
            self::defaultConfig() + ['image_urls' => ['allowed_hosts' => ['example.org']]],
            self::exposeDriver(...)
        );

        $this->expectExceptionMessage('host "example.com" is not allowed');
        $this->encodeImageUrl($container);
    }

    private static function exposeDriver(ContainerBuilder $container): void
    {
        $container->setAlias('test.driver', 'laulamanapps_receipt_printer.driver.star_micronics')->setPublic(true);
    }

    private function encodeImageUrl(ContainerBuilder $container): void
    {
        $transport = $this->createStub(PrinterTransportInterface::class);
        $settings = (new PrinterSettingsFactory())->create(PrinterModel::MC_PRINT2, PaperWidth::SMALL);

        (new Printer($settings, $container->get('test.driver'), $transport))
            ->print(ReceiptBuilder::create()->imageUrl('https://example.com/logo.png')->build());
    }

    #[Test]
    public function itPrintsWithTheDriverOfAnotherBrand(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr((string) stream_socket_get_name($server, false), ':'), 1);
        $bar = ['model' => 'Acme A1', 'paper' => 'large', 'transport' => ['type' => 'socket', 'host' => '127.0.0.1', 'port' => $port]];
        $config = self::defaultConfig();
        $config['printers']['bar'] = $bar;
        $container = $this->compileContainer($config, static function (ContainerBuilder $container): void {
            $container->register(AcmeDriver::class, AcmeDriver::class)->setAutoconfigured(true);
        });
        $this->assertInstanceOf(Printer::class, $container->get('laulamanapps_receipt_printer.printer.front_desk'));

        $container->get('laulamanapps_receipt_printer.printer.bar')->print(ReceiptBuilder::create()->text('Hi')->build());

        $this->assertSame('ACME:Hi', fread(stream_socket_accept($server, 5), 100));
    }

    #[Test]
    public function itPrintsADataUrlWithoutImageUrls(): void
    {
        $image = imagecreatetruecolor(8, 8); // black
        ob_start();
        imagepng($image);
        $url = 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr((string) stream_socket_get_name($server, false), ':'), 1);
        $bar = ['model' => 'mC-Print2', 'paper' => 'small', 'transport' => ['type' => 'socket', 'host' => '127.0.0.1', 'port' => $port]];
        $container = $this->compileContainer(['printers' => ['bar' => $bar]]);

        $container->get(Printer::class)->print(ReceiptBuilder::create()->imageUrl($url)->build());

        $this->assertStringContainsString(
            "\x1B\x1D\x53\x01\x01\x00\x08\x00\x00".str_repeat("\xFF", 8),
            (string) fread(stream_socket_accept($server, 5), 1000)
        );
    }

    #[Test]
    #[TestWith(['LauLamanApps\ReceiptPrinter\StarMicronics\Image\ImageFetcher'])]
    #[TestWith([ImageFetcherInterface::class])]
    public function itUsesTheImageFetcherOfTheApplication(string $id): void
    {
        $container = $this->compileContainer(self::defaultConfig(), static function (ContainerBuilder $container) use ($id): void {
            self::exposeDriver($container);
            $container->register($id, OwnImageFetcher::class);
        });

        $this->expectExceptionMessage('own fetcher');
        $this->encodeImageUrl($container);
    }
}
