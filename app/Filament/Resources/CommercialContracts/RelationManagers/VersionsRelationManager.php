<?php

namespace App\Filament\Resources\CommercialContracts\RelationManagers;

use App\Models\CommercialContract;
use App\Models\ContractVersion;
use App\Services\ContractVersioningService;
use Filament\Actions\CreateAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Laravel\Prompts\Key;

class VersionsRelationManager extends RelationManager
{
    protected static string $relationship = 'versions';

    public function form(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                DatePicker::make('effective_from'),
                DatePicker::make('effective_to'),
                Select::make('rate_type')
                    ->options([
                        'percentage' => 'Percentual',
                        'fixed' => 'Fixa',
                        'tiered' => 'Escalonada',
                    ]),
                TextInput::make('rate_bps')
                    ->label('Honorários da cobrança (pontos-base, 100 = 1%)')
                    ->helperText('Sobre o valor recebido enquanto o caso não está na etapa judicial.')
                    ->numeric()
                    ->minValue(0),
                TextInput::make('judicial_rate_bps')
                    ->label('Honorários na etapa judicial (pontos-base, 100 = 1%)')
                    ->helperText('Sem valor, recebimentos de casos no judicial ficam sem honorários definidos e o mês não fecha.')
                    ->numeric()
                    ->minValue(0),
                Toggle::make('fee_on_direct_payments')
                    ->label('Cobrar honorários de pagamentos feitos direto na escola')
                    ->default(true),
                TextInput::make('fixed_fee_cents')
                    ->label('Valor fixo (centavos)')
                    ->numeric()
                    ->minValue(0),
                TextInput::make('billing_closing_day')
                    ->numeric()
                    ->minValue(1)
                    ->maxValue(31),
                CheckboxList::make('eligible_components')
                    ->options([
                        'principal' => 'Principal',
                        'interest' => 'Juros',
                        'fine' => 'Multa',
                        'correction' => 'Correção monetária',
                    ])
                    ->columns(2)
                    ->columnSpanFull(),
                KeyValue::make('rate_tiers')
                    ->columnSpanFull(),
                KeyValue::make('approval_rules')
                    // Keys read by AgreementService; a missing key sends proposals to manager approval.
                    ->helperText('Chaves de negociação: max_discount_bps (desconto máx., 100 = 1%), max_installments (parcelas máx.), min_entry_bps (entrada mín., 100 = 1%). Sem limite configurado, a proposta exige aprovação do gestor.')
                    ->columnSpanFull(),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('version_number')
            ->defaultSort('version_number', 'desc')
            ->columns([
                TextColumn::make('version_number')
                    ->label('Versão')
                    ->prefix('v')
                    ->sortable(),
                TextColumn::make('rate_type')
                    ->badge()
                    ->placeholder('-'),
                TextColumn::make('rate_bps')
                    ->label('Cobrança (bps)')
                    ->placeholder('-'),
                TextColumn::make('judicial_rate_bps')
                    ->label('Judicial (bps)')
                    ->placeholder('-'),
                TextColumn::make('effective_from')
                    ->date()
                    ->placeholder('-'),
                TextColumn::make('effective_to')
                    ->date()
                    ->placeholder('-'),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                //
            ])
            ->headerActions([
                CreateAction::make()
                    ->label('Nova versão')
                    ->using(function (array $data, RelationManager $livewire): ContractVersion {
                        /** @var CommercialContract $contract */
                        $contract = $livewire->getOwnerRecord();

                        return app(ContractVersioningService::class)->createVersion($contract, $data);
                    }),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }
}
