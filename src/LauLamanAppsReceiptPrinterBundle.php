<?php

declare(strict_types=1);

namespace LauLamanApps\ReceiptPrinter\Symfony;

use LauLamanApps\ReceiptPrinter\Application\Printer;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Queue\PrintJobQueueInterface;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Transport\CloudPrntQueueTransport;
use LauLamanApps\ReceiptPrinter\Domain\Contract\ConfigurablePrinterDriverInterface;
use LauLamanApps\ReceiptPrinter\Domain\Contract\ImageFetcherInterface;
use LauLamanApps\ReceiptPrinter\Infrastructure\Image\HttpImageFetcher;
use LauLamanApps\ReceiptPrinter\StarMicronics\Driver\PrinterDriver;
use LauLamanApps\ReceiptPrinter\StarMicronics\Driver\PrinterDriverFactory;
use LauLamanApps\ReceiptPrinter\StarMicronics\PrinterSettingsFactory;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

final class LauLamanAppsReceiptPrinterBundle extends AbstractBundle
{
    public const DRIVER_TAG = 'laulamanapps_receipt_printer.driver';

    /** Where the interface was before receipt-printer 1.3; applications may have a service with this name. */
    private const OLD_IMAGE_FETCHER = 'LauLamanApps\ReceiptPrinter\StarMicronics\Image\ImageFetcher';

    protected string $extensionAlias = 'receipt_printer';

    public function configure(DefinitionConfigurator $definition): void
    {
        // @formatter:off
        $definition->rootNode()
            ->children()
                ->scalarNode('default_printer')
                    ->info('Name of the printer to autowire for the Printer type; defaults to the first configured printer.')
                    ->defaultNull()
                ->end()
                ->arrayNode('image_urls')
                    ->info('Lets receipts contain images from a http(s) URL, which this server downloads.')
                    ->canBeEnabled()
                    ->children()
                        ->arrayNode('allowed_hosts')
                            ->info('E.g. "example.com" or "*.example.com"; empty allows every public host')
                            ->scalarPrototype()->cannotBeEmpty()->end()
                        ->end()
                        ->booleanNode('allow_private_networks')
                            ->info('Also allow hosts in your own network. Only safe when you control all URLs.')
                            ->defaultFalse()
                        ->end()
                        ->integerNode('timeout')->info('Seconds per image')->min(1)->defaultValue(5)->end()
                        ->integerNode('max_bytes')->info('Maximum file size')->min(1)->defaultValue(5_000_000)->end()
                    ->end()
                ->end()
                ->arrayNode('printers')
                    ->useAttributeAsKey('name')
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('model')
                                ->info('Name of a model of an installed driver; the Star driver has "mC-Print2", "mC-Print3" and "TSP650 II"')
                                ->isRequired()
                                ->cannotBeEmpty()
                            ->end()
                            ->enumNode('paper')
                                ->values(['small', 'large'])
                                ->info('Paper width: small (58mm) or large (80mm)')
                                ->defaultValue('small')
                            ->end()
                            ->arrayNode('transport')
                                ->isRequired()
                                ->children()
                                    ->enumNode('type')
                                        ->values(['socket', 'usb', 'cups', 'bluetooth', 'ipp', 'cloudprnt'])
                                        ->isRequired()
                                    ->end()
                                    ->scalarNode('host')->info('Host/IP for the socket transport')->defaultNull()->end()
                                    ->integerNode('port')->info('Port for the socket transport')->defaultValue(9100)->end()
                                    ->scalarNode('device')->info('Device path for the usb transport')->defaultValue('/dev/usb/lp0')->end()
                                    ->scalarNode('printer_name')->info('Queue name for the cups transport')->defaultNull()->end()
                                    ->scalarNode('address')->info('Address for the bluetooth transport')->defaultNull()->end()
                                    ->integerNode('channel')->info('Channel for the bluetooth transport')->defaultValue(1)->end()
                                    ->scalarNode('serial')->info('Serial for the ipp transport')->defaultNull()->end()
                                    ->scalarNode('mac')->info('Printer MAC address for the cloudprnt transport')->defaultNull()->end()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
        // @formatter:on
    }

    public function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new class(self::OLD_IMAGE_FETCHER) implements CompilerPassInterface {
            public function __construct(private readonly string $oldName)
            {
            }

            public function process(ContainerBuilder $container): void
            {
                if ($container->has($this->oldName) && !$container->has(ImageFetcherInterface::class)) {
                    $container->setAlias(ImageFetcherInterface::class, $this->oldName);
                }
            }
        });
    }

    /** @param array{default_printer: ?string, image_urls: array<string, mixed>, printers: array<string, array<string, mixed>>} $config */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $services = $container->services();

        $builder->registerForAutoconfiguration(ConfigurablePrinterDriverInterface::class)->addTag(self::DRIVER_TAG);

        $imageUrls = $config['image_urls'];
        if ($imageUrls['enabled']) {
            $services->set('laulamanapps_receipt_printer.image_fetcher', HttpImageFetcher::class)
                ->args([
                    $imageUrls['allowed_hosts'],
                    $imageUrls['allow_private_networks'],
                    $imageUrls['timeout'],
                    $imageUrls['max_bytes'],
                ]);
            $services->alias(ImageFetcherInterface::class, 'laulamanapps_receipt_printer.image_fetcher');
            $services->alias(self::OLD_IMAGE_FETCHER, 'laulamanapps_receipt_printer.image_fetcher');
        }

        $services->set('laulamanapps_receipt_printer.driver.star_micronics', PrinterDriver::class)
            ->factory([inline_service(PrinterDriverFactory::class), 'create'])
            ->args([service(ImageFetcherInterface::class)->nullOnInvalid()])
            ->tag(self::DRIVER_TAG);

        $services->set('laulamanapps_receipt_printer.settings_factory.star_micronics', PrinterSettingsFactory::class);
        $services->alias(PrinterSettingsFactory::class, 'laulamanapps_receipt_printer.settings_factory.star_micronics');

        $cloudPrntTransports = array_keys(array_filter(
            $config['printers'],
            static fn (array $printer) => ($printer['transport']['type'] ?? null) === 'cloudprnt'
        ));

        if ($cloudPrntTransports !== [] && !class_exists(CloudPrntQueueTransport::class)) {
            throw new \LogicException(sprintf(
                'Star CloudPRNT support is not installed, but printer(s) "%s" use the cloudprnt transport. '
                . 'Install it by running: composer require laulamanapps/receipt-printer-cloudprnt-symfony',
                implode('", "', $cloudPrntTransports)
            ));
        }

        $services->set('laulamanapps_receipt_printer.printer_registry', PrinterRegistry::class)
            ->args([
                tagged_iterator(self::DRIVER_TAG),
                $config['printers'],
                $config['default_printer'],
                // Provided by receipt-printer-cloudprnt-symfony, or by the application.
                service(PrintJobQueueInterface::class)->nullOnInvalid(),
            ])
            ->public();
        $services->alias(PrinterRegistry::class, 'laulamanapps_receipt_printer.printer_registry');

        foreach (array_keys($config['printers']) as $name) {
            $services->set('laulamanapps_receipt_printer.printer.'.$name, Printer::class)
                ->factory([service('laulamanapps_receipt_printer.printer_registry'), 'get'])
                ->args([$name])
                ->public();

            $builder->registerAliasForArgument(
                'laulamanapps_receipt_printer.printer.'.$name,
                Printer::class,
                $name.'Printer'
            );
        }

        $default = $config['default_printer'] ?? array_key_first($config['printers']);
        if ($default !== null) {
            if (!isset($config['printers'][$default])) {
                throw new \InvalidArgumentException(sprintf(
                    'Unknown default_printer "%s". Configured printers: %s',
                    $default,
                    implode(', ', array_keys($config['printers']))
                ));
            }

            $services->alias(Printer::class, 'laulamanapps_receipt_printer.printer.'.$default)->public();
        }
    }
}
