<?php

namespace App\Filament\Resources\Schools\Schemas;

use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class SchoolForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('legal_entity_id')
                    ->relationship('legalEntity', 'legal_name')
                    ->searchable()
                    ->preload()
                    ->required(),
                TextInput::make('name')
                    ->placeholder('Nome da escola')
                    ->required(),
                TextInput::make('legal_name')
                    ->placeholder('Razão social')
                    ->required(),
                TextInput::make('cnpj')
                    ->mask('99.999.999/9999-99')
                    ->placeholder('00.000.000/0000-00')
                    ->required(),
                TextInput::make('email')
                    ->placeholder('E-mail')
                    ->email()
                    ->required(),
                TextInput::make('phone')
                    ->tel()
                    ->mask('(99) 99999-9999')
                    ->placeholder('(00) 00000-0000')
                    ->required(),
                TextInput::make('address')
                    ->placeholder('Rua Exemplo, 123, complemento')
                    ->required(),
                TextInput::make('city')
                    ->placeholder('Cidade')
                    ->required(),
                TextInput::make('state')
                    ->placeholder('UF')
                    ->required(),
                TextInput::make('zip_code')
                    ->placeholder('00000-000')
                    ->mask('99999-999')
                    ->required(),
                TextInput::make('country')
                    ->placeholder('País')
                    ->required()
                    ->default('Brasil'),
                TextInput::make('website')
                    ->placeholder('www.example.com')
                    ->url(),
                // Matches the DB enum (active|inactive); free text would fail on save.
                Select::make('status')
                    ->options(['active' => 'Ativa', 'inactive' => 'Inativa'])
                    ->required()
                    ->default('active'),
                Section::make('Arquivos')
                    ->description('Identidade visual da escola (logo e favicon).')
                    ->columnSpanFull()
                    ->columns(2)
                    ->components([
                        // No SVG: files on the public disk are served from the app's own
                        // origin, and an SVG opened directly runs its embedded scripts.
                        FileUpload::make('logo')
                            ->image()
                            ->disk('public')
                            ->directory('schools/logos')
                            ->acceptedFileTypes(['image/jpeg', 'image/webp', 'image/png']),
                        FileUpload::make('favicon')
                            ->image()
                            ->disk('public')
                            ->directory('schools/favicons')
                            ->acceptedFileTypes(['image/x-icon', 'image/vnd.microsoft.icon', 'image/jpeg', 'image/webp', 'image/png']),
                    ]),
            ]);
    }
}
