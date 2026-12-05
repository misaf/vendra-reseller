<?php

declare(strict_types=1);

namespace Misaf\VendraReseller\Filament\Pages\Invoices\Actions;

use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Misaf\VendraSubscription\Models\SubscriptionInvoice;
use Misaf\VendraSubscription\Support\SubscriptionInvoicePdf;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class DownloadSubscriptionInvoiceTableAction extends Action
{
    public static function getDefaultName(): string
    {
        return 'download';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->action(fn (SubscriptionInvoice $record): StreamedResponse => response()->streamDownload(
                function () use ($record): void {
                    echo SubscriptionInvoicePdf::render($record);
                },
                $record->downloadName(),
                ['Content-Type' => 'application/pdf'],
            ));
    }
}
