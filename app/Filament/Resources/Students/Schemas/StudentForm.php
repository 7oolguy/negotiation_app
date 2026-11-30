<?php

namespace App\Filament\Resources\Students\Schemas;

use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rules\Unique;

class StudentForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Dados do aluno')
                    ->description('Dados de matrícula e situação acadêmica.')
                    ->columnSpanFull()
                    ->columns(2)
                    ->schema([
                        Select::make('school_id')
                            ->relationship('school', 'name')
                            ->placeholder('Selecione a escola')
                            ->searchable()
                            ->preload()
                            ->live()
                            ->required(),
                        TextInput::make('name')
                            ->placeholder('Nome completo do aluno')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('cpf')
                            ->label('CPF')
                            ->placeholder('000.000.000-00')
                            ->mask('999.999.999-99')
                            ->dehydrateStateUsing(fn (?string $state): ?string => $state ? preg_replace('/\D/', '', $state) : null),
                        TextInput::make('enrollment_code')
                            ->label('Matrícula (RA)')
                            ->placeholder('e.g. 2026-00412')
                            ->helperText('RA único do aluno na escola selecionada.')
                            ->unique(
                                table: 'students',
                                column: 'enrollment_code',
                                ignoreRecord: true,
                                modifyRuleUsing: fn (Unique $rule, Get $get): Unique => $rule->where('school_id', $get('school_id')),
                            ),
                        DatePicker::make('birth_date')
                            ->placeholder('dd/mm/yyyy'),
                        TextInput::make('grade_level')
                            ->placeholder('e.g. 5º Ano EF / 2ª Série EM'),
                        Select::make('status')
                            ->options([
                                'active' => 'Ativo',
                                'inactive' => 'Inativo',
                                'graduated' => 'Formado',
                            ])
                            ->default('active')
                            ->required(),
                    ]),
                Section::make('Responsáveis')
                    ->description('Vincule um ou mais responsáveis financeiros/pedagógicos a este aluno.')
                    ->columnSpanFull()
                    ->schema([
                        Select::make('guardians')
                            ->relationship(
                                name: 'guardians',
                                titleAttribute: 'name',
                                modifyQueryUsing: fn (Builder $query, Get $get): Builder => $query->when(
                                    $get('school_id'),
                                    fn (Builder $q, int $schoolId): Builder => $q->where('school_id', $schoolId),
                                ),
                            )
                            ->placeholder('Selecione um ou mais responsáveis')
                            ->multiple()
                            ->preload()
                            ->searchable(),
                    ]),
            ]);
    }
}
