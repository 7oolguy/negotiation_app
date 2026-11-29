<?php

namespace App\Filament\Resources\ExternalPaymentReports;

use App\Filament\Resources\Debts\Pages\ViewDebt;
use App\Filament\Resources\ExternalPaymentReports\Pages\ListExternalPaymentReports;
use App\Models\ExternalPaymentReport;
use App\Models\User;
use App\Services\PaymentReconciliationService;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

/**
 * Finance queue for payments reported outside BomTrato. Verifying creates
 * the transaction; commission on it still needs manual attribution (Phase 8).
 */
class ExternalPaymentReportResource extends Resource
{
    protected static ?string $model = ExternalPaymentReport::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::Banknotes;

    protected static ?string $modelLabel = 'Pagamento Externo';

    protected static ?string $pluralModelLabel = 'Pagamentos Externos';

    protected static string|UnitEnum|null $navigationGroup = 'Financeiro';

    public static function getNavigationBadge(): ?string
    {
        $pending = ExternalPaymentReport::where('status', ExternalPaymentReport::STATUS_PENDING)->count();

        return $pending > 0 ? (string) $pending : null;
    }

    public static function table(Table $table): Table
    {
        $brl = static fn (?int $cents): string => $cents === null ? '—' : 'R$ '.number_format($cents / 100, 2, ',', '.');

        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['debt.school', 'debt.student']))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')->label('Informado em')->dateTime('d/m/Y H:i'),
                TextColumn::make('debt.school.name')->label('Escola'),
                TextColumn::make('debt_id')->label('Dívida')
                    ->formatStateUsing(fn (int $state, ExternalPaymentReport $r): string => "#{$state} · {$r->debt?->student?->name}")
                    ->url(fn (ExternalPaymentReport $r): string => ViewDebt::getUrl(['record' => $r->debt_id])),
                TextColumn::make('reported_amount_cents')->label('Valor informado')->formatStateUsing(fn ($state) => $brl($state)),
                TextColumn::make('paid_on')->label('Pago em')->date('d/m/Y'),
                TextColumn::make('payment_method')->label('Forma')->placeholder('—'),
                TextColumn::make('status')->label('Status')->badge()
                    ->formatStateUsing(fn (string $state): string => ['pending' => 'Pendente', 'verified' => 'Verificado', 'rejected' => 'Reprovado'][$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        ExternalPaymentReport::STATUS_VERIFIED => 'success',
                        ExternalPaymentReport::STATUS_REJECTED => 'danger',
                        default => 'warning',
                    }),
                TextColumn::make('verified_amount_cents')->label('Valor verificado')->formatStateUsing(fn ($state) => $brl($state))->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options(['pending' => 'Pendente', 'verified' => 'Verificado', 'rejected' => 'Reprovado'])
                    ->default(ExternalPaymentReport::STATUS_PENDING),
            ])
            ->recordActions([
                Action::make('evidence')
                    ->label('Comprovante')->icon(Heroicon::PaperClip)->color('gray')
                    ->visible(fn (ExternalPaymentReport $r): bool => filled($r->evidence_path))
                    ->url(fn (ExternalPaymentReport $r): string => route('external-payments.evidence', $r))
                    ->openUrlInNewTab(),
                Action::make('verify')
                    ->label('Verificar')->icon(Heroicon::CheckCircle)->color('success')
                    ->visible(fn (ExternalPaymentReport $r): bool => $r->status === ExternalPaymentReport::STATUS_PENDING)
                    ->modalDescription('Confirme somente após conferir o crédito no extrato da escola.')
                    ->schema([
                        TextInput::make('verified_amount_cents')
                            ->label('Valor conferido (centavos)')
                            ->numeric()->integer()->minValue(1)
                            ->default(fn (ExternalPaymentReport $record): int => $record->reported_amount_cents)
                            ->required(),
                        Textarea::make('notes')->label('Como foi conferido')->required()->rows(2),
                    ])
                    ->action(fn (ExternalPaymentReport $record, array $data) => self::decide(
                        fn (PaymentReconciliationService $s, User $u) => $s->verifyExternalReport($record, (int) $data['verified_amount_cents'], $u, $data['notes']),
                        'Pagamento externo verificado',
                    )),
                Action::make('reject')
                    ->label('Reprovar')->icon(Heroicon::NoSymbol)->color('danger')
                    ->visible(fn (ExternalPaymentReport $r): bool => $r->status === ExternalPaymentReport::STATUS_PENDING)
                    ->schema([Textarea::make('reason')->label('Motivo')->required()->rows(2)])
                    ->action(fn (ExternalPaymentReport $record, array $data) => self::decide(
                        fn (PaymentReconciliationService $s, User $u) => $s->rejectExternalReport($record, $u, $data['reason']),
                        'Relato reprovado',
                    )),
            ]);
    }

    private static function decide(callable $call, string $successTitle): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        try {
            $call(app(PaymentReconciliationService::class), $user);
            Notification::make()->title($successTitle)->success()->send();
        } catch (DomainException $e) {
            Notification::make()->title('Operação bloqueada')->body($e->getMessage())->danger()->send();
        }
    }

    public static function getPages(): array
    {
        return ['index' => ListExternalPaymentReports::route('/')];
    }
}
