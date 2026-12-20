# Receipt Printer for Symfony

Symfony bundle for [`receipt-printer`](https://github.com/LauLamanApps/receipt-printer). Set up your receipt printers in YAML and inject them as
services.

**[Full documentation](https://laulamanapps.github.io/receipt-printer/)** · [Symfony](https://laulamanapps.github.io/receipt-printer/frameworks/symfony/) · [Build a receipt](https://laulamanapps.github.io/receipt-printer/building-receipts/)

## Installation

```bash
composer require laulamanapps/receipt-printer-symfony
```

Symfony Flex registers the bundle. Without Flex, add
`LauLamanApps\ReceiptPrinter\Symfony\LauLamanAppsReceiptPrinterBundle` to `config/bundles.php`.

## Quick reference

```yaml
# config/packages/receipt_printer.yaml
receipt_printer:
    default_printer: front_desk
    printers:
        front_desk:
            model: 'mC-Print2' # mC-Print2 | mC-Print3 | TSP650 II
            paper: small       # small (58 mm) | large (80 mm)
            transport:
                type: socket
                host: 192.168.0.12
        kitchen:
            model: 'TSP650 II'
            paper: large
            transport:
                type: usb
                device: /dev/usb/lp0
```

| `type` | Options |
|---|---|
| `socket` | `host`, `port` (9100) |
| `usb` | `device` (`/dev/usb/lp0`) |
| `cups` | `printer_name` |
| `bluetooth` | `address`, `channel` (1) |
| `ipp` | `serial` |
| `cloudprnt` | `mac`; needs [receipt-printer-cloudprnt-symfony](https://github.com/LauLamanApps/receipt-printer-cloudprnt-symfony) |

```php
use LauLamanApps\ReceiptPrinter\Application\Printer;
use LauLamanApps\ReceiptPrinter\Domain\ReceiptBuilder;

final readonly class ReceiptPrinting
{
    public function __construct(
        private Printer $printer,        // default_printer
        private Printer $kitchenPrinter, // printers.kitchen
    ) {
    }

    public function hello(): void
    {
        $this->printer->print(ReceiptBuilder::create()->text('Hello')->newline()->cut()->build());
    }
}
```

| To | Use |
|---|---|
| Choose a printer at runtime | `PrinterRegistry::get('kitchen')` |
| [Allow images from a URL](https://laulamanapps.github.io/receipt-printer/frameworks/symfony/#images-from-a-url) | `image_urls` in the configuration |
| [Add a driver for another brand](https://laulamanapps.github.io/receipt-printer/extending/#your-own-driver) | A service that implements `ConfigurablePrinterDriverInterface` |

## Tests

```bash
composer install
composer test
```

## License

[MIT](LICENSE)
