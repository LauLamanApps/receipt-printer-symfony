# LauLaman Receipt Printer Symfony Bundle

Symfony integration for [`laulamanapps/receipt-printer`](../receipt-printer). Configure your
receipt printers in YAML and autowire ready-to-use `Printer` services.

## Installation

```bash
composer require laulamanapps/receipt-printer-symfony-bundle
```

Register the bundle (done automatically with Symfony Flex):

```php
// config/bundles.php
return [
    // ...
    LauLamanApps\ReceiptPrinter\Symfony\LauLamanAppsReceiptPrinterBundle::class => ['all' => true],
];
```

## Configuration

```yaml
# config/packages/receipt_printer.yaml
receipt_printer:
    default_printer: front_desk
    printers:
        front_desk:
            model: 'mC-Print2'          # mC-Print2 | mC-Print3 | TSP650 II
            paper: small                 # small (58mm) | large (80mm)
            transport:
                type: socket             # socket | usb | cups | bluetooth | ipp
                host: 10.0.8.179
                port: 9100
        kitchen:
            model: 'mC-Print3'
            paper: large
            transport:
                type: cups
                printer_name: kitchen-printer
```

### Transport options

| type        | options                              |
|-------------|--------------------------------------|
| `socket`    | `host` (required), `port` (9100)     |
| `usb`       | `device` (`/dev/usb/lp0`)            |
| `cups`      | `printer_name` (required)            |
| `bluetooth` | `address` (required), `channel` (1)  |
| `ipp`       | `serial` (required)                  |

## Usage

The default printer autowires on the `Printer` type; additional printers autowire
by name (`$frontDeskPrinter`, `$kitchenPrinter`):

```php
use LauLamanApps\ReceiptPrinter\Application\Printer;
use LauLamanApps\ReceiptPrinter\Domain\ReceiptBuilder;

final class ReceiptController
{
    public function __construct(
        private readonly Printer $printer,          // default_printer
        private readonly Printer $kitchenPrinter,   // printers.kitchen
    ) {}

    public function print(): void
    {
        $receipt = ReceiptBuilder::create()
            ->text('Hello from Symfony')
            ->newline()
            ->cut(partial: true)
            ->build();

        $this->printer->print($receipt);
    }
}
```

Or fetch printers dynamically through the registry:

```php
use LauLamanApps\ReceiptPrinter\Symfony\PrinterRegistry;

$printer = $registry->get('front_desk');
$registry->getDefault()->print($receipt);
```

## Star CloudPRNT (optional)

Let printers pull jobs over http(s) instead of pushing to them (useful behind
NAT). CloudPRNT support ships as a separate package — install it first:

```bash
composer require laulamanapps/receipt-printer-cloudprnt
```

(Enabling `receipt_printer.cloudprnt` or using a `cloudprnt` transport without
it aborts container compilation with exactly that instruction.)

Then enable the server and give the printer a `cloudprnt` transport:

```yaml
# config/packages/receipt_printer.yaml
receipt_printer:
    cloudprnt:
        enabled: true
        queue: doctrine   # or "filesystem" (default) with queue_dir
        # queue_dir: '%kernel.project_dir%/var/cloudprnt'
    printers:
        front_desk:
            model: 'mC-Print2'
            paper: small
            transport:
                type: cloudprnt
                mac: '00:11:62:aa:bb:cc'   # the printer's MAC address
```

```yaml
# config/routes/receipt_printer.yaml
receipt_printer_cloudprnt:
    resource: '@LauLamanAppsReceiptPrinterBundle/config/routes.php'
    prefix: /cloudprnt
    trailing_slash_on_root: false
```

Point the printer's CloudPRNT server URL at `https://your-app/cloudprnt`.
`$printer->print($receipt)` now enqueues a job which the printer downloads and
prints on its next poll. The `CloudPrntServer` service is available for custom
endpoints or re-queueing failed jobs.

With `queue: doctrine` jobs are stored in the `cloudprnt_print_job` table.
The entity mapping is registered automatically — just generate and run a
migration (`doctrine:migrations:diff` && `doctrine:migrations:migrate`).

## Custom drivers

Tag any `PrinterDriverInterface` service with `laulamanapps_receipt_printer.driver`
to make it available to the registry. The Star Micronics driver is registered
out of the box.

## Tests

```bash
composer install
composer test
```
