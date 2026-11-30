<?php

namespace App\Filament\Resources\Debts\Schemas;

use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;

class DebtForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Dados do caso')
                    ->description('Vincule este débito à escola, ao aluno, ao responsável financeiro e ao contrato de matrícula.')
                    ->columnSpanFull()
                    ->columns(2)
                    ->schema([
                        Select::make('school_id')
                            ->relationship('school', 'name')
                            ->placeholder('Selecione a escola')
                            ->searchable()
                            ->preload()
                            ->live()
                            ->afterStateUpdated(function (Set $set): void {
                                $set('student_id', null);
                                $set('guardian_id', null);
                                $set('enrollment_contract_id', null);
                            })
                            ->required(),
                        Select::make('student_id')
                            ->relationship(
                                name: 'student',
                                titleAttribute: 'name',
                                modifyQueryUsing: fn (Builder $query, Get $get): Builder => $query->when(
                                    $get('school_id'),
                                    fn (Builder $q, int $schoolId): Builder => $q->where('school_id', $schoolId),
                                ),
                            )
                            ->placeholder('Selecione o aluno')
                            ->searchable()
                            ->preload()
                            ->live()
                            ->required(),
                        Select::make('guardian_id')
                            ->relationship(
                                name: 'guardian',
                                titleAttribute: 'name',
                                modifyQueryUsing: fn (Builder $query, Get $get): Builder => $query->when(
                                    $get('school_id'),
                                    fn (Builder $q, int $schoolId): Builder => $q->where('school_id', $schoolId),
                                ),
                            )
                            ->placeholder('Selecione o responsável financeiro')
                            ->searchable()
                            ->preload()
                            ->required(),
                        Select::make('enrollment_contract_id')
                            ->relationship(
                                name: 'enrollmentContract',
                                titleAttribute: 'contract_number',
                                modifyQueryUsing: fn (Builder $query, Get $get): Builder => $query
                                    ->when(
                                        $get('school_id'),
                                        fn (Builder $q, int $schoolId): Builder => $q->where('school_id', $schoolId),
                                    )
                                    ->when(
                                        $get('student_id'),
                                        fn (Builder $q, int $studentId): Builder => $q->where('student_id', $studentId),
                                    ),
                            )
                            ->placeholder('Contrato de matrícula (opcional)')
                            ->searchable()
                            ->preload(),
                        TextInput::make('external_reference')
                            ->label('Referência externa')
                            ->placeholder('ex.: ERP-2026-9912')
                            ->helperText('ID no ERP/financeiro da escola, usado para evitar importação duplicada.'),
                        Select::make('status')
                            ->options([
                                'imported' => 'Importada',
                                'pending_verification' => 'Aguardando verificação',
                                'ready_for_collection' => 'Pronta para cobrança',
                                'active_collection' => 'Em cobrança ativa',
                                'negotiating' => 'Em negociação',
                                'agreed' => 'Com acordo',
                                'settled' => 'Quitada',
                                'written_off' => 'Baixada',
                            ])
                            ->default('imported')
                            ->required(),
                    ]),
                Section::make('Valores (em centavos)')
                    ->description('Valores em centavos (100 = R$ 1,00), sem casas decimais, para evitar erros de arredondamento.')
                    ->columnSpanFull()
                    ->columns(2)
                    ->schema([
                        TextInput::make('principal_cents')
                            ->label('Principal (centavos)')
                            ->placeholder('ex.: 150000 para R$ 1.500,00')
                            ->numeric()
                            ->minValue(0)
                            ->default(0)
                            ->required(),
                        TextInput::make('interest_cents')
                            ->label('Juros (centavos)')
                            ->placeholder('0')
                            ->numeric()
                            ->minValue(0)
                            ->default(0)
                            ->required(),
                        TextInput::make('fine_cents')
                            ->label('Multa (centavos)')
                            ->placeholder('0')
                            ->numeric()
                            ->minValue(0)
                            ->default(0)
                            ->required(),
                        TextInput::make('correction_cents')
                            ->label('Correção monetária (centavos)')
                            ->placeholder('0')
                            ->numeric()
                            ->minValue(0)
                            ->default(0)
                            ->required(),
                    ]),
                Section::make('Retenções operacionais')
                    ->description('Retenções pausam a cobrança ou o faturamento sem mudar o status da dívida.')
                    ->columnSpanFull()
                    ->columns(3)
                    ->schema([
                        Toggle::make('is_disputed')
                            ->label('Contestada')
                            ->helperText('Pausa a cobrança enquanto a contestação é analisada.')
                            ->default(false),
                        Toggle::make('is_suspended')
                            ->label('Suspensa')
                            ->helperText('Pausada temporariamente pela escola ou pelo jurídico.')
                            ->default(false),
                        Toggle::make('under_payment_verification')
                            ->label('Pagamento em verificação')
                            ->helperText('Aguardando confirmação de um pagamento feito direto à escola.')
                            ->default(false),
                    ]),
                Section::make('Observações')
                    ->columnSpanFull()
                    ->schema([
                        Textarea::make('notes')
                            ->placeholder('Contexto do débito, origem ou instruções da escola...')
                            ->rows(3),
                    ]),
            ]);
    }
}
