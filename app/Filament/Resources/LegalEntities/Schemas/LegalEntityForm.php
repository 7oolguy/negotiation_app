<?php

namespace App\Filament\Resources\LegalEntities\Schemas;

use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;

class LegalEntityForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('legal_name')
                    ->placeholder('Razão social Ltda.')
                    ->required(),
                TextInput::make('trade_name')
                    ->placeholder('Nome fantasia'),
                TextInput::make('cnpj')
                    ->label('CNPJ')
                    ->mask('99.999.999/9999-99')
                    ->placeholder('00.000.000/0000-00')
                    ->required(),
                TextInput::make('email')
                    ->label('E-mail')
                    ->placeholder('exemple@email.com')
                    ->email()
                    ->required(),
                TextInput::make('phone')
                    ->tel()
                    ->mask('(99) 99999-9999')
                    ->placeholder('(00) 00000-0000')
                    ->required(),
                TextInput::make('address')
                    ->placeholder('Rua Exemplo, 123, bairro, cidade')
                    ->required(),
                TextInput::make('city')
                    ->placeholder('São Paulo')
                    ->required(),
                TextInput::make('state')
                    ->placeholder('SP')
                    ->required(),
                TextInput::make('zip_code')
                    ->mask('99999-999')
                    ->placeholder('00000-000')
                    ->required(),
                TextInput::make('country')
                    ->placeholder('Brasil')
                    ->default('Brasil')
                    ->required(),
                Toggle::make('is_active')
                    ->default(true),
            ]);
    }
}
