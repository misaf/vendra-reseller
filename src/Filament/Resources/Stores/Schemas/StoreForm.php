<?php

declare(strict_types=1);

namespace Misaf\VendraReseller\Filament\Resources\Stores\Schemas;

use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Livewire\Component as Livewire;
use Misaf\VendraStore\Filament\Schemas\StorefrontConfigurationFields;
use Misaf\VendraStore\Models\StoreDomain;
use Misaf\VendraUser\Support\UserRules;

final class StoreForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->label(__('vendra-reseller::attributes.name'))
                    ->required()
                    ->maxLength(255)
                    ->visibleOn('edit'),

                Textarea::make('description')
                    ->label(__('vendra-reseller::attributes.description'))
                    ->rows(4)
                    ->maxLength(2000)
                    ->visibleOn('edit')
                    ->columnSpanFull(),

                TextInput::make('domain')
                    ->afterStateUpdated(fn (Livewire $livewire) => $livewire->validateOnly('data.domain'))
                    ->helperText(__('vendra-reseller::attributes.domain_helper_text'))
                    ->label(__('vendra-reseller::attributes.domain'))
                    ->live(onBlur: true)
                    ->maxLength(255)
                    ->required()
                    ->rules(StoreDomain::activeDomainRules())
                    ->dehydrateStateUsing(fn (?string $state): ?string => $state === null
                        ? null
                        : StoreDomain::normalizeDomain($state))
                    ->visibleOn('create'),

                TextInput::make('email')
                    ->afterStateUpdated(fn (Livewire $livewire) => $livewire->validateOnly('data.email'))
                    ->label(__('vendra-reseller::attributes.email'))
                    ->email()
                    ->extraAttributes(['dir' => 'ltr'])
                    ->live(onBlur: true)
                    ->maxLength(255)
                    ->required()
                    ->rules(UserRules::email())
                    ->visibleOn('create'),

                Grid::make(2)
                    ->schema([...StorefrontConfigurationFields::creationIdentityFields(optional: false), ...StorefrontConfigurationFields::localeFields(), ...StorefrontConfigurationFields::creationLocaleNames()])
                    ->visibleOn('create')
                    ->columnSpanFull(),
            ])
            ->columns(2);
    }
}
