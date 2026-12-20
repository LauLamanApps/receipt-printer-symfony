<?php

declare(strict_types=1);

namespace Tests\Unit\LauLamanApps\ReceiptPrinter\Symfony;

use LauLamanApps\ReceiptPrinter\Domain\Command\Command;
use LauLamanApps\ReceiptPrinter\Domain\Command\Draw\Text;
use LauLamanApps\ReceiptPrinter\Domain\Contract\ConfigurablePrinterDriverInterface;
use LauLamanApps\ReceiptPrinter\Domain\Enum\FontType;
use LauLamanApps\ReceiptPrinter\Domain\Enum\PaperWidth;
use LauLamanApps\ReceiptPrinter\Domain\Enum\PrinterModelInterface;
use LauLamanApps\ReceiptPrinter\Domain\PrinterSetting\Dpi;
use LauLamanApps\ReceiptPrinter\Domain\PrinterSetting\Margin;
use LauLamanApps\ReceiptPrinter\Domain\PrinterSetting\SupportedFont;
use LauLamanApps\ReceiptPrinter\Domain\PrinterSetting\SupportedFont\CharacterSize;
use LauLamanApps\ReceiptPrinter\Domain\PrinterSettings;
use LauLamanApps\ReceiptPrinter\Domain\PrinterSettingsInterface;

enum AcmeModel: string implements PrinterModelInterface
{
    case A1 = 'Acme A1';
}

/** A driver of another brand, which only prints text. */
final class AcmeDriver implements ConfigurablePrinterDriverInterface
{
    public function getModels(): array
    {
        return AcmeModel::cases();
    }

    public function supports(PrinterModelInterface $model): bool
    {
        return $model instanceof AcmeModel;
    }

    public function createSettings(PrinterModelInterface $model, PaperWidth $paperWidth): PrinterSettings
    {
        $fonts = [new SupportedFont(FontType::A, new CharacterSize(12, 24))];

        return new PrinterSettings('Acme', $model, new Dpi(203), $paperWidth, new Margin(0), $fonts);
    }

    public function encode(PrinterSettingsInterface $printerSettings, Command ...$commands): string
    {
        $bytes = 'ACME:';
        foreach ($commands as $command) {
            $bytes .= $command instanceof Text ? $command->value : '';
        }

        return $bytes;
    }
}
