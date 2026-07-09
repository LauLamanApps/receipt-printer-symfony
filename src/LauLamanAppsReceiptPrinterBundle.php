<?php

declare(strict_types=1);

namespace LauLamanApps\ReceiptPrinter\Symfony;

use Doctrine\Bundle\DoctrineBundle\DependencyInjection\Compiler\DoctrineOrmMappingsPass;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use LauLamanApps\ReceiptPrinter\Application\Printer;
use Symfony\Component\DependencyInjection\Definition;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Queue\Doctrine\DoctrinePrintJob;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Queue\Doctrine\DoctrinePrintJobQueue;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Queue\FilesystemPrintJobQueue;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Queue\PrintJobQueueInterface;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Server\CloudPrntServer;
use LauLamanApps\ReceiptPrinter\StarMicronics\Driver\PrinterDriver;
use LauLamanApps\ReceiptPrinter\StarMicronics\Driver\PrinterDriverFactory;
use LauLamanApps\ReceiptPrinter\StarMicronics\PrinterSettingsFactory;
use LauLamanApps\ReceiptPrinter\Symfony\Controller\CloudPrntController;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

final class LauLamanAppsReceiptPrinterBundle extends AbstractBundle
{
    public const DRIVER_TAG = 'laulamanapps_receipt_printer.driver';

    protected string $extensionAlias = 'receipt_printer';

    public function build(ContainerBuilder $container): void
    {
        parent::build($container);

        // Map the CloudPRNT job entity so "cloudprnt.queue: doctrine" works
        // without any mapping configuration in the application. The
        // createAttributeMappingDriver() helper is not used because it passes
        // a constructor argument that Doctrine ORM 3 no longer accepts.
        if (class_exists(DoctrineOrmMappingsPass::class) && class_exists(DoctrinePrintJob::class)) {
            $driver = new Definition(AttributeDriver::class, [
                [\dirname((string) (new \ReflectionClass(DoctrinePrintJob::class))->getFileName())],
            ]);

            $container->addCompilerPass(new DoctrineOrmMappingsPass(
                $driver,
                ['LauLamanApps\ReceiptPrinter\CloudPrnt\Queue\Doctrine'],
                []
            ));
        }
    }

    public function configure(DefinitionConfigurator $definition): void
    {
        // @formatter:off
        $definition->rootNode()
            ->children()
                ->scalarNode('default_printer')
                    ->info('Name of the printer to autowire for the Printer type; defaults to the first configured printer.')
                    ->defaultNull()
                ->end()
                ->arrayNode('cloudprnt')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultFalse()->end()
                        ->enumNode('queue')
                            ->values(['filesystem', 'doctrine'])
                            ->info('Job storage: "filesystem" writes to queue_dir, "doctrine" stores jobs in the cloudprnt_print_job table')
                            ->defaultValue('filesystem')
                        ->end()
                        ->scalarNode('queue_dir')
                            ->info('Directory where queued CloudPRNT jobs are stored (filesystem queue only)')
                            ->defaultValue('%kernel.project_dir%/var/cloudprnt')
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('printers')
                    ->useAttributeAsKey('name')
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('model')
                                ->info('Printer model, e.g. "mC-Print2", "mC-Print3", "TSP650 II"')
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

    /** @param array{default_printer: ?string, printers: array<string, array<string, mixed>>} $config */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $services = $container->services();

        $services->set('laulamanapps_receipt_printer.driver.star_micronics', PrinterDriver::class)
            ->factory([inline_service(PrinterDriverFactory::class), 'create'])
            ->tag(self::DRIVER_TAG);

        $services->set('laulamanapps_receipt_printer.settings_factory.star_micronics', PrinterSettingsFactory::class);
        $services->alias(PrinterSettingsFactory::class, 'laulamanapps_receipt_printer.settings_factory.star_micronics');

        $cloudPrntEnabled = $config['cloudprnt']['enabled'];

        $cloudPrntTransports = array_keys(array_filter(
            $config['printers'],
            static fn (array $printer) => ($printer['transport']['type'] ?? null) === 'cloudprnt'
        ));

        if (($cloudPrntEnabled || $cloudPrntTransports !== []) && !class_exists(CloudPrntServer::class)) {
            $reason = $cloudPrntEnabled
                ? '"receipt_printer.cloudprnt.enabled" is set to true'
                : sprintf('printer(s) "%s" use the cloudprnt transport', implode('", "', $cloudPrntTransports));

            throw new \LogicException(sprintf(
                'Star CloudPRNT support is not installed, but %s. '
                . 'Install it by running: composer require laulamanapps/receipt-printer-cloudprnt',
                $reason
            ));
        }

        if ($cloudPrntEnabled) {
            if ($config['cloudprnt']['queue'] === 'doctrine') {
                $services->set('laulamanapps_receipt_printer.cloudprnt.queue', DoctrinePrintJobQueue::class)
                    ->args([service('doctrine.orm.entity_manager')]);
            } else {
                $services->set('laulamanapps_receipt_printer.cloudprnt.queue', FilesystemPrintJobQueue::class)
                    ->args([$config['cloudprnt']['queue_dir']]);
            }
            $services->alias(PrintJobQueueInterface::class, 'laulamanapps_receipt_printer.cloudprnt.queue');

            $services->set('laulamanapps_receipt_printer.cloudprnt.server', CloudPrntServer::class)
                ->args([service('laulamanapps_receipt_printer.cloudprnt.queue')])
                ->public();
            $services->alias(CloudPrntServer::class, 'laulamanapps_receipt_printer.cloudprnt.server');

            $services->set(CloudPrntController::class)
                ->args([service('laulamanapps_receipt_printer.cloudprnt.server')])
                ->tag('controller.service_arguments')
                ->public();
        }

        $services->set('laulamanapps_receipt_printer.printer_registry', PrinterRegistry::class)
            ->args([
                tagged_iterator(self::DRIVER_TAG),
                service('laulamanapps_receipt_printer.settings_factory.star_micronics'),
                $config['printers'],
                $config['default_printer'],
                $cloudPrntEnabled ? service('laulamanapps_receipt_printer.cloudprnt.queue') : null,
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
