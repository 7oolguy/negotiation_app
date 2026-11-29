<?php

namespace App\Filament\Resources\AttributionDecisions;

use App\Filament\Resources\AttributionDecisions\Pages\ListAttributionDecisions;
use App\Filament\Resources\Debts\Pages\ViewDebt;
use App\Filament\Support\Money;
use App\Models\AttributionDecision;
use App\Models\CollectionAction;
use App\Models\PaymentTransaction;
use App\Models\User;
use App\Services\AttributionService;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Text;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

/**
 * Finance queue: decide whether each recovered payment is attributable to
 * documented collection work. Manual for every payment until the commercial
 * attribution rules are defined.
 */
class AttributionDecisionResource extends Resource
{
    protected static ?string $model = AttributionDecision::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::Scale;

    protected static ?string $modelLabel = 'Atribuição';

    protected static ?string $pluralModelLabel = 'Atribuições';

    protected static string|UnitEnum|null $navigationGroup = 'Financeiro';

    public static function getNavigationBadge(): ?string
    {
        $pending = AttributionDecision::where('status', AttributionDecision::STATUS_PENDING)->count();

        return $pending > 0 ? (string) $pending : null;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['allocation.transaction', 'debt.school', 'debt.student', 'contractVersion', 'decider']))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('allocation.transaction.paid_at')->label('Pago em')->dateTime('d/m/Y H:i'),
                TextColumn::make('debt.school.name')->label('Escola'),
                TextColumn::make('debt_id')->label('Dívida')
                    ->formatStateUsing(fn (int $state, AttributionDecision $r): string => "#{$state} · {$r->debt?->student?->name}")
                    ->url(fn (AttributionDecision $r): string => ViewDebt::getUrl(['record' => $r->debt_id])),
                TextColumn::make('allocation.transaction.source')->label('Origem')->badge()
                    ->formatStateUsing(fn (string $state): string => $state === PaymentTransaction::SOURCE_EXTERNAL ? 'Pago direto à escola' : 'BomTrato')
                    ->color(fn (string $state): string => $state === PaymentTransaction::SOURCE_EXTERNAL ? 'warning' : 'gray'),
                TextColumn::make('net')->label('Valor líquido')
                    ->state(fn (AttributionDecision $r): string => Money::brl($r->allocation->amount_cents - $r->allocation->reversedCents())),
                TextColumn::make('status')->label('Status')->badge()
                    ->formatStateUsing(fn (string $state): string => AttributionDecision::STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        AttributionDecision::STATUS_ATTRIBUTED => 'success',
                        AttributionDecision::STATUS_NOT_ATTRIBUTED => 'gray',
                        default => 'warning',
                    })
                    ->description(fn (AttributionDecision $r): ?string => $r->reason),
                TextColumn::make('eligible_cents')->label('Base da comissão')->formatStateUsing(fn ($state): string => Money::brl($state))->placeholder('—'),
                TextColumn::make('decider.name')->label('Decidido por')->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('status')->options(AttributionDecision::STATUSES)->default(AttributionDecision::STATUS_PENDING),
            ])
            ->recordActions([self::attributeAction(), self::rejectAction()]);
    }

    private static function attributeAction(): Action
    {
        return Action::make('attribute')
            ->label('Atribuir')->icon(Heroicon::CheckCircle)->color('success')
            ->visible(fn (AttributionDecision $r): bool => $r->status === AttributionDecision::STATUS_PENDING)
            ->modalHeading('Atribuir recuperação à cobrança')
            ->schema(fn (AttributionDecision $record): array => [
                Text::make(sprintf(
                    'Pago em %s · valor líquido %s · %s',
                    $record->allocation->transaction->paid_at->format('d/m/Y H:i'),
                    Money::brl($record->allocation->amount_cents - $record->allocation->reversedCents()),
                    $record->allocation->transaction->source === PaymentTransaction::SOURCE_EXTERNAL
                        ? 'pagamento direto à escola: exige análise criteriosa'
                        : 'pago pelo BomTrato',
                )),
                CheckboxList::make('collection_action_ids')
                    ->label('Ações de cobrança que embasam a atribuição')
                    ->helperText('Somente ações desta dívida registradas antes do pagamento.')
                    ->options(fn (): array => CollectionAction::query()
                        ->where('debt_id', $record->debt_id)
                        ->where('acted_at', '<=', $record->allocation->transaction->paid_at)
                        ->orderByDesc('acted_at')
                        ->get()
                        ->mapWithKeys(fn (CollectionAction $a): array => [$a->id => sprintf(
                            '%s · %s · %s%s',
                            $a->acted_at->format('d/m/Y H:i'),
                            CollectionAction::CHANNELS[$a->channel] ?? $a->channel,
                            CollectionAction::OUTCOMES[$a->outcome] ?? $a->outcome,
                            $a->is_internal ? ' (nota interna)' : '',
                        )])
                        ->all())
                    ->required(),
                TextInput::make('eligible_cents')
                    ->label('Base da comissão (centavos)')
                    ->helperText('Componentes elegíveis são definidos por contrato; ajuste se parte do valor não for comissionável.')
                    ->numeric()->integer()->minValue(1)
                    ->default($record->allocation->amount_cents - $record->allocation->reversedCents())
                    ->required(),
                Textarea::make('reason')->label('Justificativa')->required()->rows(2),
            ])
            ->action(fn (AttributionDecision $record, array $data) => self::run(
                fn (AttributionService $s, User $u) => $s->decide($record, true, $u, $data['reason'], array_map('intval', $data['collection_action_ids']), (int) $data['eligible_cents']),
                'Recuperação atribuída',
            ));
    }

    private static function rejectAction(): Action
    {
        return Action::make('reject')
            ->label('Não atribuir')->icon(Heroicon::NoSymbol)->color('gray')
            ->visible(fn (AttributionDecision $r): bool => $r->status === AttributionDecision::STATUS_PENDING)
            ->schema([Textarea::make('reason')->label('Justificativa')->required()->rows(2)])
            ->action(fn (AttributionDecision $record, array $data) => self::run(
                fn (AttributionService $s, User $u) => $s->decide($record, false, $u, $data['reason']),
                'Marcado como não atribuído',
            ));
    }

    /** Run a service call, surfacing domain rule violations as notifications. */
    public static function run(callable $call, string $successTitle): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        try {
            $call(app(AttributionService::class), $user);
            Notification::make()->title($successTitle)->success()->send();
        } catch (DomainException $e) {
            Notification::make()->title('Operação bloqueada')->body($e->getMessage())->danger()->send();
        }
    }

    public static function getPages(): array
    {
        return ['index' => ListAttributionDecisions::route('/')];
    }
}
