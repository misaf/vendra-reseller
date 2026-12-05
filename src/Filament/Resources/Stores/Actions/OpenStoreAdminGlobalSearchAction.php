<?php

declare(strict_types=1);

namespace Misaf\VendraReseller\Filament\Resources\Stores\Actions;

use Filament\Actions\Action;
use Misaf\VendraStore\Models\Store;

final class OpenStoreAdminGlobalSearchAction extends Action
{
    public static function getDefaultName(): string
    {
        return 'openAdmin';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->url(fn (Store $record): string => $record->adminUrl(), shouldOpenInNewTab: true);
    }
}
