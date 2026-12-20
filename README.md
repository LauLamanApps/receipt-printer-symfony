# LauLaman Receipt Printer Symfony Bundle

Symfony integration for [`laulamanapps/receipt-printer`](https://github.com/LauLamanApps/receipt-printer). Configure your
receipt printers in YAML and autowire ready-to-use `Printer` services.

## Installation

```bash
composer require laulamanapps/receipt-printer-symfony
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
                type: socket             # socket | usb | cups | bluetooth | ipp | cloudprnt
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
| `cloudprnt` | `mac` (required), see below          |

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

Printers can also pull their jobs over http(s), which is useful behind NAT.
Install
[`laulamanapps/receipt-printer-cloudprnt-symfony`](https://github.com/LauLamanApps/receipt-printer-cloudprnt-symfony)
and give the printer a `cloudprnt` transport with its `mac`.

## Custom drivers

Tag any `PrinterDriverInterface` service with `laulamanapps_receipt_printer.driver`
to make it available to the registry. The Star Micronics driver is registered
out of the box.

## Images from a URL

Receipts with an image from a http(s) URL need this setting, because your server downloads the image:

```yaml
receipt_printer:
    image_urls:
        enabled: true
        allowed_hosts: ['example.com', '*.example.com'] # empty: every public host
        # allow_private_networks: false  # only safe when you control all URLs
        # timeout: 5                     # seconds per image
        # max_bytes: 5000000
```

It also applies to printers from `receipt-printer-cloudprnt-symfony`. To download images your own way, register a service for
`LauLamanApps\ReceiptPrinter\StarMicronics\Image\ImageFetcher` and leave the setting off.

## Tests

```bash
composer install
composer test
```

## License

[MIT](LICENSE)
