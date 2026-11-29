<?php

namespace App\Filament\Resources\Debts\RelationManagers;

use App\Models\Agreement;
use App\Models\AgreementInstallment;
use App\Models\Debt;
use App\Models\User;
use App\Services\AgreementService;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

/**
 * Negotiation builder and approval flow inside the debt case view.
 * All state changes are delegated to AgreementService; school users only see.
 */
class AgreementsRelationManager extends RelationManager
{
    protected static string $relationship = 'agreements';

    protected static ?string $title = 'Negociações e Acordos';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->canAccessSchoolId((int) $ownerRecord->school_id);
    }

    public function table(Table $table): Table
    {
        $brl = static fn (?int $cents): string => 'R$ '.number_format(((int) $cents) / 100, 2, ',', '.');

        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['creator', 'approver', 'installments']))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')
                    ->label('Criado em')
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),
                TextColumn::make('kind')
                    ->label('Tipo')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => Agreement::KINDS[$state] ?? $state),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => Agreement::STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        Agreement::STATUS_SIGNED, Agreement::STATUS_COMPLETED => 'success',
                        Agreement::STATUS_PENDING_APPROVAL => 'warning',
                        Agreement::STATUS_BROKEN, Agreement::STATUS_REJECTED => 'danger',
                        default => 'gray',
                    })
                    ->description(fn (Agreement $record): ?string => $record->requires_approval && $record->approval_reasons
                        ? implode(' ', $record->approval_reasons)
                        : null)
                    ->wrap(),
                TextColumn::make('negotiated_total_cents')
                    ->label('Valor negociado')
                    ->formatStateUsing(fn (int $state): string => $brl($state))
                    ->description(fn (Agreement $record): string => 'Original '.$brl($record->originalTotalCents())
                        .($record->discount_cents > 0 ? ' · desconto '.$brl($record->discount_cents) : '')),
                TextColumn::make('installments_count')
                    ->label('Plano')
                    ->formatStateUsing(fn (Agreement $record): string => ($record->entry_amount_cents > 0 ? 'Entrada '.$brl($record->entry_amount_cents).' + ' : '')
                        .$record->installments_count.'x')
                    ->description(fn (Agreement $record): string => '1º venc. '.$record->first_due_date->format('d/m/Y')),
                TextColumn::make('creator.name')
                    ->label('Proposto por'),
                TextColumn::make('approver.name')
                    ->label('Decisão por')
                    ->placeholder('Dentro dos limites'),
            ])
            ->headerActions([
                $this->proposeAction($brl),
            ])
            ->recordActions([
                $this->scheduleAction($brl),
                $this->approveAction(),
                $this->rejectAction(),
                $this->signAction(),
                Action::make('evidence')
                    ->label('Evidência')
                    ->icon(Heroicon::PaperClip)
                    ->color('gray')
                    ->visible(fn (Agreement $record): bool => filled($record->acceptance_evidence_path)
                        && Auth::user()?->can('downloadEvidence', $record))
                    ->url(fn (Agreement $record): string => route('agreements.evidence', $record))
                    ->openUrlInNewTab(),
                $this->closeAction('markBroken', 'Quebrado', Heroicon::ExclamationTriangle, 'danger',
                    fn (Agreement $r): bool => in_array($r->status, [Agreement::STATUS_APPROVED, Agreement::STATUS_SIGNED], true)),
                $this->closeAction('cancel', 'Cancelar', Heroicon::XCircle, 'gray',
                    fn (Agreement $r): bool => $r->isOpen()),
            ]);
    }

    private function proposeAction(callable $brl): Action
    {
        return Action::make('propose')
            ->label('Nova Negociação')
            ->icon(Heroicon::Plus)
            ->visible(fn (): bool => $this->isOperator())
            ->modalHeading('Nova promessa ou acordo')
            ->schema([
                Text::make(function () use ($brl): string {
                    /** @var Debt $debt */
                    $debt = $this->getOwnerRecord();
                    $limits = app(AgreementService::class)->authorizedLimits($debt);
                    $fmt = static fn (?int $bps): string => $bps === null ? 'não configurado' : number_format($bps / 100, 2, ',', '.').'%';

                    return 'Valor original: '.$brl($debt->totalAmountCents())
                        .' · Limites do contrato: desconto máx. '.$fmt($limits['max_discount_bps'])
                        .', parcelas máx. '.($limits['max_installments'] ?? 'não configurado')
                        .', entrada mín. '.$fmt($limits['min_entry_bps'])
                        .'. Fora dos limites → aprovação do gestor.';
                }),
                Select::make('kind')
                    ->label('Tipo')
                    ->options(Agreement::KINDS)
                    ->default(Agreement::KIND_AGREEMENT)
                    ->live()
                    ->required(),
                TextInput::make('discount_cents')
                    ->label('Desconto (centavos)')
                    ->numeric()->integer()->minValue(0)->default(0)->required(),
                TextInput::make('entry_amount_cents')
                    ->label('Entrada (centavos)')
                    ->numeric()->integer()->minValue(0)->default(0)
                    ->visible(fn (Get $get): bool => $get('kind') === Agreement::KIND_AGREEMENT),
                TextInput::make('installments_count')
                    ->label('Parcelas (além da entrada)')
                    ->numeric()->integer()->minValue(0)->maxValue(360)->default(1)
                    ->visible(fn (Get $get): bool => $get('kind') === Agreement::KIND_AGREEMENT),
                DatePicker::make('first_due_date')
                    ->label(fn (Get $get): string => $get('kind') === Agreement::KIND_PROMISE ? 'Data prometida' : 'Primeiro vencimento')
                    ->minDate(today())
                    ->default(today()->addDays(7))
                    ->required(),
                Textarea::make('notes')
                    ->label('Observações internas')
                    ->helperText('Nunca exibidas para a escola.')
                    ->rows(2),
            ])
            ->action(function (array $data): void {
                $this->runService(fn (AgreementService $s, User $u) => $s->propose($this->getOwnerRecord(), $data, $u), 'Negociação registrada');
            });
    }

    private function scheduleAction(callable $brl): Action
    {
        return Action::make('schedule')
            ->label('Parcelas')
            ->icon(Heroicon::CalendarDays)
            ->color('gray')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Fechar')
            ->schema(fn (Agreement $record): array => $record->installments
                ->map(fn (AgreementInstallment $i) => Text::make(sprintf(
                    '%s · venc. %s · %s · %s',
                    $i->isEntry() ? 'Entrada' : "Parcela {$i->installment_number}",
                    $i->due_date->format('d/m/Y'),
                    $brl($i->amount_cents),
                    AgreementInstallment::STATUSES[$i->status] ?? $i->status,
                )))
                ->all());
    }

    private function approveAction(): Action
    {
        return Action::make('approve')
            ->label('Aprovar')
            ->icon(Heroicon::CheckCircle)
            ->color('success')
            ->visible(fn (Agreement $record): bool => $record->status === Agreement::STATUS_PENDING_APPROVAL && $this->isApprover())
            ->schema([
                Textarea::make('notes')->label('Observações da aprovação')->rows(2),
            ])
            ->action(function (Agreement $record, array $data): void {
                $this->runService(fn (AgreementService $s, User $u) => $s->approve($record, $u, $data['notes'] ?? null), 'Acordo aprovado');
            });
    }

    private function rejectAction(): Action
    {
        return Action::make('reject')
            ->label('Reprovar')
            ->icon(Heroicon::NoSymbol)
            ->color('danger')
            ->visible(fn (Agreement $record): bool => $record->status === Agreement::STATUS_PENDING_APPROVAL && $this->isApprover())
            ->schema([
                Textarea::make('reason')->label('Motivo')->required()->rows(2),
            ])
            ->action(function (Agreement $record, array $data): void {
                $this->runService(fn (AgreementService $s, User $u) => $s->reject($record, $u, $data['reason']), 'Acordo reprovado');
            });
    }

    private function signAction(): Action
    {
        return Action::make('sign')
            ->label('Registrar Assinatura')
            ->icon(Heroicon::PencilSquare)
            ->color('success')
            ->visible(fn (Agreement $record): bool => $this->isOperator()
                && $record->kind === Agreement::KIND_AGREEMENT
                && $record->status === Agreement::STATUS_APPROVED)
            ->modalDescription('A assinatura formaliza o acordo, mas não quita a dívida: a baixa só ocorre após a confirmação dos pagamentos.')
            ->schema([
                Select::make('acceptance_channel')
                    ->label('Canal do aceite')
                    ->options(Agreement::ACCEPTANCE_CHANNELS)
                    ->required(),
                DateTimePicker::make('accepted_at')
                    ->label('Data/hora do aceite')
                    ->maxDate(now())
                    ->default(now())
                    ->required(),
                FileUpload::make('acceptance_evidence_path')
                    ->label('Evidência do aceite (disco privado)')
                    ->disk('private')
                    ->directory('agreement-evidence')
                    ->visibility('private')
                    ->storeFileNamesIn('acceptance_evidence_original_name')
                    ->required(),
            ])
            ->action(function (Agreement $record, array $data): void {
                $this->runService(fn (AgreementService $s, User $u) => $s->sign($record, $data, $u), 'Assinatura registrada');
            });
    }

    private function closeAction(string $name, string $label, Heroicon $icon, string $color, callable $visibleFor): Action
    {
        return Action::make($name)
            ->label($label)
            ->icon($icon)
            ->color($color)
            ->visible(fn (Agreement $record): bool => $this->isOperator() && $visibleFor($record))
            ->requiresConfirmation()
            ->schema([
                Textarea::make('reason')->label('Motivo')->required()->rows(2),
            ])
            ->action(function (Agreement $record, array $data) use ($name): void {
                $this->runService(
                    fn (AgreementService $s, User $u) => $name === 'markBroken'
                        ? $s->markBroken($record, $data['reason'], $u)
                        : $s->cancel($record, $data['reason'], $u),
                    'Negociação encerrada',
                );
            });
    }

    /** Run a service call, surfacing domain rule violations as notifications. */
    private function runService(callable $call, string $successTitle): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        try {
            $call(app(AgreementService::class), $user);
            $this->getOwnerRecord()->refresh();

            Notification::make()->title($successTitle)->success()->send();
        } catch (DomainException|InvalidArgumentException $e) {
            Notification::make()->title('Operação bloqueada')->body($e->getMessage())->danger()->send();
        }
    }

    private function isOperator(): bool
    {
        $user = Auth::user();

        return $user instanceof User && ! $user->isSchoolScoped();
    }

    private function isApprover(): bool
    {
        $user = Auth::user();

        return $this->isOperator() && $user->hasAnyRole(AgreementService::APPROVER_ROLES);
    }
}
