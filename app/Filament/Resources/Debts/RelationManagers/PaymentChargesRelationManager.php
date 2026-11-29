<?php

namespace App\Filament\Resources\Debts\RelationManagers;

use App\Models\AgreementInstallment;
use App\Models\Debt;
use App\Models\PaymentCharge;
use App\Models\SchoolPaymentAccount;
use App\Models\User;
use App\Services\ChargeService;
use Carbon\CarbonImmutable;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Text;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

/** Pix/boleto charges for the debt. Issuing goes through ChargeService. */
class PaymentChargesRelationManager extends RelationManager
{
    protected static string $relationship = 'paymentCharges';

    protected static ?string $title = 'Cobranças (Pix/Boleto)';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->canAccessSchoolId((int) $ownerRecord->school_id);
    }

    public function table(Table $table): Table
    {
        $brl = static fn (?int $cents): string => 'R$ '.number_format(((int) $cents) / 100, 2, ',', '.');

        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')->label('Emitida em')->dateTime('d/m/Y H:i'),
                TextColumn::make('method')->label('Meio')->badge()->formatStateUsing(fn (string $state): string => strtoupper($state)),
                TextColumn::make('pivot.amount_cents')->label('Valor desta dívida')
                    ->formatStateUsing(fn ($state): string => $brl((int) $state))
                    ->description(fn (PaymentCharge $r): string => 'Total da cobrança '.$brl($r->amount_cents)),
                TextColumn::make('due_date')->label('Vencimento')->date('d/m/Y'),
                TextColumn::make('status')->label('Status')->badge()
                    ->formatStateUsing(fn (string $state): string => PaymentCharge::STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        PaymentCharge::STATUS_PAID => 'success',
                        PaymentCharge::STATUS_PARTIALLY_PAID => 'warning',
                        PaymentCharge::STATUS_CREATED => 'gray',
                        default => 'danger',
                    }),
            ])
            ->headerActions([$this->issueAction($brl)])
            ->recordActions([
                // The payer link is a bearer link; only the operations team handles it.
                Action::make('payerLink')
                    ->label('Link do pagador')
                    ->icon(Heroicon::Link)
                    ->color('gray')
                    ->visible(fn (): bool => $this->isOperator())
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Fechar')
                    ->schema(fn (PaymentCharge $record): array => [
                        Text::make('Envie este link somente ao responsável financeiro:'),
                        TextInput::make('url')->label('Link')->default(route('payer.charge', $record->public_token))->readOnly()->copyable(),
                    ]),
            ]);
    }

    private function issueAction(callable $brl): Action
    {
        return Action::make('issueCharge')
            ->label('Gerar Cobrança')
            ->icon(Heroicon::QrCode)
            ->visible(fn (): bool => $this->isOperator())
            ->schema([
                Select::make('school_payment_account_id')
                    ->label('Conta recebedora')
                    ->options(fn (): array => $this->accountOptions())
                    ->default(fn (): ?int => array_key_first($this->accountOptions()))
                    ->helperText('Somente contas verificadas da escola desta dívida.')
                    ->required(),
                Select::make('method')
                    ->label('Meio de pagamento')
                    ->options([PaymentCharge::METHOD_PIX => 'Pix', PaymentCharge::METHOD_BOLETO => 'Boleto'])
                    ->default(PaymentCharge::METHOD_PIX)
                    ->required(),
                Select::make('agreement_installment_id')
                    ->label('Parcela do acordo')
                    ->placeholder('Saldo da dívida (sem parcela específica)')
                    ->options(fn (): array => $this->agreementInstallmentOptions($brl))
                    ->visible(fn (): bool => $this->agreementInstallmentOptions($brl) !== [])
                    ->live()
                    ->afterStateUpdated(fn ($state, callable $set) => $state
                        ? $set('amount_cents', AgreementInstallment::find($state)?->remainingCents())
                        : null),
                TextInput::make('amount_cents')
                    ->label('Valor (centavos)')
                    ->numeric()->integer()->minValue(1)
                    ->default(fn (): int => $this->defaultAmount())
                    ->required(),
                DatePicker::make('due_date')
                    ->label('Vencimento')
                    ->minDate(today())
                    ->default(today()->addDays(3))
                    ->required(),
            ])
            ->action(function (array $data): void {
                /** @var Debt $debt */
                $debt = $this->getOwnerRecord();
                $user = Auth::user();
                abort_unless($user instanceof User, 403);

                try {
                    $account = SchoolPaymentAccount::findOrFail($data['school_payment_account_id']);
                    $installment = filled($data['agreement_installment_id'] ?? null)
                        ? AgreementInstallment::findOrFail($data['agreement_installment_id'])
                        : null;

                    app(ChargeService::class)->issue(
                        $account,
                        [['debt' => $debt, 'amount_cents' => (int) $data['amount_cents'], 'agreement_installment' => $installment]],
                        $data['method'],
                        CarbonImmutable::parse($data['due_date']),
                        $user,
                    );

                    Notification::make()->title('Cobrança emitida')->body('Copie o link do pagador na lista de cobranças.')->success()->send();
                } catch (DomainException|InvalidArgumentException $e) {
                    Notification::make()->title('Cobrança não emitida')->body($e->getMessage())->danger()->send();
                }
            });
    }

    /** @return array<int, string> */
    private function accountOptions(): array
    {
        /** @var Debt $debt */
        $debt = $this->getOwnerRecord();

        return SchoolPaymentAccount::query()
            ->where('verification_status', SchoolPaymentAccount::STATUS_VERIFIED)
            ->get()
            ->filter(fn (SchoolPaymentAccount $a): bool => $a->coversSchool($debt->school))
            ->mapWithKeys(fn (SchoolPaymentAccount $a): array => [$a->id => "{$a->beneficiary_name} ({$a->provider})"])
            ->all();
    }

    /** @return array<int, string> */
    private function agreementInstallmentOptions(callable $brl): array
    {
        /** @var Debt $debt */
        $debt = $this->getOwnerRecord();

        return $debt->activeAgreement()?->installments
            ->filter(fn (AgreementInstallment $i): bool => $i->remainingCents() > 0)
            ->mapWithKeys(fn (AgreementInstallment $i): array => [$i->id => sprintf(
                '%s · venc. %s · saldo %s',
                $i->isEntry() ? 'Entrada' : "Parcela {$i->installment_number}",
                $i->due_date->format('d/m/Y'),
                $brl($i->remainingCents()),
            )])
            ->all() ?? [];
    }

    private function defaultAmount(): int
    {
        /** @var Debt $debt */
        $debt = $this->getOwnerRecord();
        $agreement = $debt->activeAgreement();

        return $agreement
            ? (int) $agreement->installments->sum(fn (AgreementInstallment $i) => $i->remainingCents())
            : $debt->remainingCents();
    }

    private function isOperator(): bool
    {
        $user = Auth::user();

        return $user instanceof User && ! $user->isSchoolScoped();
    }
}
