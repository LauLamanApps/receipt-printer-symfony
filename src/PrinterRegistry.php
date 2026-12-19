<?php

declare(strict_types=1);

namespace LauLamanApps\ReceiptPrinter\Symfony;

use LauLamanApps\ReceiptPrinter\Application\Printer;
use LauLamanApps\ReceiptPrinter\Application\PrinterFactory;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Queue\PrintJobQueueInterface;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Transport\CloudPrntQueueTransport;
use LauLamanApps\ReceiptPrinter\Domain\Contract\PrinterDriverInterface;
use LauLamanApps\ReceiptPrinter\Domain\Enum\PaperWidth;
use LauLamanApps\ReceiptPrinter\Domain\PrinterSettings;
use LauLamanApps\ReceiptPrinter\StarMicronics\PrinterModel;
use LauLamanApps\ReceiptPrinter\StarMicronics\PrinterSettingsFactory;

/**
 * Builds and caches Printer instances from the bundle configuration.
 */
final class PrinterRegistry
{
    private readonly PrinterFactory $printerFactory;

    /** @var list<PrinterDriverInterface> */
    private readonly array $drivers;

    /** @var array<string, Printer> */
    private array $printers = [];

    /**
     * @param iterable<PrinterDriverInterface> $drivers
     * @param array<string, array{model: string, paper: string, transport: array<string, mixed>}> $printersConfig
     */
    public function __construct(
        iterable $drivers,
        private readonly PrinterSettingsFactory $settingsFactory,
        private readonly array $printersConfig,
        private readonly ?string $defaultPrinter = null,
        private readonly ?PrintJobQueueInterface $cloudPrntQueue = null,
    ) {
        $this->drivers = iterator_to_array(
            $drivers instanceof \Traversable ? $drivers : new \ArrayIterator($drivers),
            false
        );
        $this->printerFactory = new PrinterFactory(...$this->drivers);
    }

    /** @return list<string> */
    public function getPrinterNames(): array
    {
        return array_keys($this->printersConfig);
    }

    public function has(string $name): bool
    {
        return isset($this->printersConfig[$name]);
    }

    public function get(string $name): Printer
    {
        if (!isset($this->printersConfig[$name])) {
            throw new \InvalidArgumentException(sprintf(
                'Unknown printer "%s". Configured printers: %s',
                $name,
                implode(', ', $this->getPrinterNames()) ?: '(none)'
            ));
        }

        return $this->printers[$name] ??= $this->build($name, $this->printersConfig[$name]);
    }

    public function getDefault(): Printer
    {
        $name = $this->defaultPrinter ?? array_key_first($this->printersConfig);

        if ($name === null) {
            throw new \LogicException('No printers are configured under "receipt_printer.printers".');
        }

        return $this->get($name);
    }

    /** @param array{model: string, paper: string, transport: array<string, mixed>} $config */
    private function build(string $name, array $config): Printer
    {
        $settings = $this->settingsFactory->create(
            PrinterModel::from($config['model']),
            match ($config['paper']) {
                'small' => PaperWidth::SMALL,
                'large' => PaperWidth::LARGE,
                default => throw new \InvalidArgumentException(
                    sprintf('Unknown paper width "%s" for printer "%s".', $config['paper'], $name)
                ),
            }
        );

        $transport = $config['transport'];

        return match ($transport['type']) {
            'socket' => $this->printerFactory->socket(
                $settings,
                $this->required($name, $transport, 'host'),
                $transport['port'] ?? 9100
            ),
            'usb' => $this->printerFactory->usb($settings, $transport['device'] ?? '/dev/usb/lp0'),
            'cups' => $this->printerFactory->cups($settings, $this->required($name, $transport, 'printer_name')),
            'bluetooth' => $this->printerFactory->bluetooth(
                $settings,
                $this->required($name, $transport, 'address'),
                $transport['channel'] ?? 1
            ),
            'ipp' => $this->printerFactory->Ipp($settings, $this->required($name, $transport, 'serial')),
            'cloudprnt' => $this->cloudPrntPrinter($name, $settings, $transport),
            default => throw new \InvalidArgumentException(
                sprintf('Unknown transport type "%s" for printer "%s".', $transport['type'], $name)
            ),
        };
    }

    /** @param array<string, mixed> $transport */
    private function cloudPrntPrinter(string $name, PrinterSettings $settings, array $transport): Printer
    {
        if (!class_exists(CloudPrntQueueTransport::class)) {
            throw new \LogicException(sprintf(
                'Printer "%s" uses the cloudprnt transport, but Star CloudPRNT support is not installed. '
                . 'Install it by running: composer require laulamanapps/receipt-printer-cloudprnt-symfony',
                $name
            ));
        }

        if ($this->cloudPrntQueue === null) {
            throw new \LogicException(sprintf(
                'Printer "%s" uses the cloudprnt transport, but there is no CloudPRNT job queue. '
                . 'Install laulamanapps/receipt-printer-cloudprnt-symfony and register its bundle.',
                $name
            ));
        }

        foreach ($this->drivers as $driver) {
            if ($driver->supports($settings->model)) {
                return new Printer(
                    $settings,
                    $driver,
                    new CloudPrntQueueTransport($this->cloudPrntQueue, $this->required($name, $transport, 'mac'))
                );
            }
        }

        throw new \LogicException("No transformer implemented for model: {$settings->model->name}");
    }

    /** @param array<string, mixed> $transport */
    private function required(string $printer, array $transport, string $key): string
    {
        $value = $transport[$key] ?? null;
        if ($value === null || $value === '') {
            throw new \InvalidArgumentException(sprintf(
                'Transport option "%s" is required for printer "%s" (transport type "%s").',
                $key,
                $printer,
                $transport['type']
            ));
        }

        return (string) $value;
    }
}
