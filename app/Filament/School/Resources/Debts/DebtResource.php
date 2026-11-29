<?php

namespace App\Filament\School\Resources\Debts;

use App\Filament\School\Resources\Debts\Pages\ListDebts;
use App\Filament\School\Resources\Debts\Pages\ViewDebt;
use App\Filament\Support\Money;
use App\Models\Agreement;
use App\Models\CollectionAction;
use App\Models\Debt;
use App\Models\PaymentTransaction;
use App\Models\User;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * School portal view of debts: read-only, scoped to the user's schools.
 * Shows only public timeline events (never internal notes) and never the
 * internal notes of agreements.
 */
class DebtResource extends Resource
{
    protected static ?string $model = Debt::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::CreditCard;

    protected static ?string $modelLabel = 'Dívida';

    protected static ?string $pluralModelLabel = 'Dívidas';

    // Read-only by construction, regardless of Shield permissions.
    public static function canViewAny(): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->isSchoolScoped();
    }

    public static function canView(Model $record): bool
    {
        return static::canViewAny() && Auth::user()->canAccessSchoolId((int) $record->school_id);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        $user = Auth::user();
        $query = parent::getEloquentQuery();

        // Fail closed: without a school user, show nothing.
        return $user instanceof User && $user->isSchoolScoped()
            ? $query->forUser($user)
            : $query->whereRaw('1 = 0');
    }

    public static function table(Table $table): Table
    {
        return $table
            // Filament injects closure arguments by name: it must be $query.
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['school', 'student', 'guardian']))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('student.name')->label('Aluno')->searchable()
                    ->description(fn (Debt $r): ?string => $r->school?->name),
                TextColumn::make('guardian.name')->label('Responsável')->searchable(),
                TextColumn::make('external_reference')->label('Referência')->searchable()->placeholder('—'),
                TextColumn::make('status')->label('Situação')->badge()
                    ->formatStateUsing(fn (string $state): string => Debt::STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        Debt::STATUS_SETTLED => 'success',
                        Debt::STATUS_AGREED, Debt::STATUS_NEGOTIATING => 'info',
                        Debt::STATUS_WRITTEN_OFF => 'gray',
                        default => 'warning',
                    })
                    ->description(fn (Debt $r): ?string => self::holdLabel($r)),
                TextColumn::make('total')->label('Valor original')->state(fn (Debt $r): string => Money::brl($r->totalAmountCents())),
                TextColumn::make('recovered')->label('Recebido')
                    ->state(fn (Debt $r): string => Money::brl((int) $r->paymentAllocations()->sum('amount_cents'))),
            ])
            ->filters([
                SelectFilter::make('status')->label('Situação')->options(Debt::STATUSES),
            ])
            ->recordActions([ViewAction::make()]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Resumo')->columns(4)->columnSpanFull()->schema([
                TextEntry::make('student.name')->label('Aluno'),
                TextEntry::make('guardian.name')->label('Responsável financeiro'),
                TextEntry::make('external_reference')->label('Referência')->placeholder('—'),
                TextEntry::make('status')->label('Situação')->badge()
                    ->formatStateUsing(fn (string $state): string => Debt::STATUSES[$state] ?? $state)
                    ->helperText(fn (Debt $r): ?string => self::holdLabel($r)),
                TextEntry::make('total')->label('Valor original')->state(fn (Debt $r): string => Money::brl($r->totalAmountCents())),
                TextEntry::make('recovered')->label('Recebido (confirmado)')
                    ->state(fn (Debt $r): string => Money::brl((int) $r->paymentAllocations()->sum('amount_cents'))),
                TextEntry::make('remaining')->label('Saldo original em aberto')
                    ->state(fn (Debt $r): string => Money::brl(in_array($r->status, [Debt::STATUS_SETTLED, Debt::STATUS_WRITTEN_OFF], true) ? 0 : $r->remainingCents())),
            ]),

            Section::make('Acordos')->columnSpanFull()->schema([
                RepeatableEntry::make('agreements')->label('Acordos')->hiddenLabel()
                    ->placeholder('Nenhuma negociação registrada.')
                    ->table([
                        TableColumn::make('Data'), TableColumn::make('Tipo'), TableColumn::make('Situação'),
                        TableColumn::make('Valor negociado'), TableColumn::make('Plano'), TableColumn::make('Pago'),
                    ])
                    ->schema([
                        TextEntry::make('created_at')->dateTime('d/m/Y'),
                        TextEntry::make('kind')->formatStateUsing(fn (string $state): string => Agreement::KINDS[$state] ?? $state),
                        TextEntry::make('status')->badge()->formatStateUsing(fn (string $state): string => Agreement::STATUSES[$state] ?? $state),
                        TextEntry::make('negotiated_total_cents')->formatStateUsing(fn (int $state): string => Money::brl($state)),
                        TextEntry::make('plan')->state(fn (Agreement $r): string => ($r->entry_amount_cents > 0 ? 'Entrada '.Money::brl($r->entry_amount_cents).' + ' : '').$r->installments_count.'x'),
                        TextEntry::make('paid')->state(fn (Agreement $r): string => Money::brl((int) $r->installments()->sum('paid_cents'))),
                    ]),
            ]),

            Section::make('Pagamentos confirmados')->columnSpanFull()->schema([
                RepeatableEntry::make('paymentAllocations')->label('Pagamentos confirmados')->hiddenLabel()
                    ->placeholder('Nenhum pagamento confirmado.')
                    ->table([TableColumn::make('Data'), TableColumn::make('Origem'), TableColumn::make('Tipo'), TableColumn::make('Valor')])
                    ->schema([
                        TextEntry::make('transaction.paid_at')->dateTime('d/m/Y'),
                        TextEntry::make('transaction.source')->formatStateUsing(fn (string $state): string => $state === PaymentTransaction::SOURCE_EXTERNAL ? 'Pago direto à escola' : 'BomTrato'),
                        TextEntry::make('transaction.type')->formatStateUsing(fn (string $state): string => $state === PaymentTransaction::TYPE_REFUND ? 'Estorno' : 'Pagamento'),
                        TextEntry::make('amount_cents')->formatStateUsing(fn (int $state): string => Money::brl($state)),
                    ]),
            ]),

            Section::make('Histórico de cobrança')->columnSpanFull()
                ->description('Somente eventos compartilhados com a escola.')
                ->schema([
                    // publicCollectionActions excludes internal notes at the query level.
                    RepeatableEntry::make('publicCollectionActions')->label('Histórico de cobrança')->hiddenLabel()
                        ->placeholder('Nenhum contato registrado.')
                        ->table([TableColumn::make('Data'), TableColumn::make('Canal'), TableColumn::make('Resultado'), TableColumn::make('Observação')])
                        ->schema([
                            TextEntry::make('acted_at')->dateTime('d/m/Y H:i'),
                            TextEntry::make('channel')->formatStateUsing(fn (string $state): string => CollectionAction::CHANNELS[$state] ?? $state),
                            TextEntry::make('outcome')->formatStateUsing(fn (string $state): string => CollectionAction::OUTCOMES[$state] ?? $state),
                            TextEntry::make('notes')->placeholder('—'),
                        ]),
                ]),
        ]);
    }

    private static function holdLabel(Debt $debt): ?string
    {
        $holds = array_filter([
            $debt->is_disputed ? 'contestada' : null,
            $debt->is_suspended ? 'suspensa' : null,
            $debt->under_payment_verification ? 'pagamento em verificação' : null,
        ]);

        return $holds === [] ? null : 'Cobrança pausada: '.implode(', ', $holds);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDebts::route('/'),
            'view' => ViewDebt::route('/{record}'),
        ];
    }
}
