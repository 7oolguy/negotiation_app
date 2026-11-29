<?php

namespace App\Filament\School\Resources\Debts\Pages;

use App\Filament\School\Resources\Debts\DebtResource;
use App\Models\Debt;
use App\Models\User;
use App\Services\PaymentReconciliationService;
use Carbon\CarbonImmutable;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;

/**
 * @property Debt $record
 */
class ViewDebt extends ViewRecord
{
    protected static string $resource = DebtResource::class;

    /** The only thing a school can do here: report a payment it received; finance verifies it. */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('reportExternalPayment')
                ->label('Informar pagamento recebido')
                ->icon(Heroicon::Banknotes)
                ->modalDescription('Use quando o responsável pagou diretamente à escola. O financeiro do escritório confere antes de dar baixa.')
                ->schema([
                    TextInput::make('amount_cents')->label('Valor pago (centavos)')->numeric()->integer()->minValue(1)->required(),
                    DatePicker::make('paid_on')->label('Data do pagamento')->maxDate(today())->required(),
                    Select::make('payment_method')->label('Forma')
                        ->options(['pix' => 'Pix', 'boleto' => 'Boleto', 'transferencia' => 'Transferência', 'dinheiro' => 'Dinheiro', 'cartao' => 'Cartão', 'outro' => 'Outro']),
                    FileUpload::make('evidence_path')->label('Comprovante')
                        ->disk('private')->directory('external-payment-evidence')->visibility('private')
                        ->storeFileNamesIn('evidence_original_name'),
                ])
                ->action(function (array $data): void {
                    $user = Auth::user();
                    abort_unless($user instanceof User, 403);

                    try {
                        app(PaymentReconciliationService::class)->reportExternalPayment(
                            $this->record, (int) $data['amount_cents'], CarbonImmutable::parse($data['paid_on']), $user, $data,
                        );
                        Notification::make()->title('Pagamento informado')->body('O escritório vai conferir e confirmar.')->success()->send();
                    } catch (DomainException $e) {
                        Notification::make()->title('Não foi possível registrar')->body($e->getMessage())->danger()->send();
                    }
                }),
        ];
    }
}
