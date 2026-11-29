<?php

namespace App\Filament\Resources\Debts\RelationManagers;

use App\Models\PaymentAllocation;
use App\Models\PaymentTransaction;
use App\Models\User;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/** Confirmed money applied to this debt (read-only; refunds show as negative rows). */
class PaymentAllocationsRelationManager extends RelationManager
{
    protected static string $relationship = 'paymentAllocations';

    protected static ?string $title = 'Pagamentos Confirmados';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->canAccessSchoolId((int) $ownerRecord->school_id);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['transaction', 'agreementInstallment', 'debtInstallment']))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('transaction.paid_at')->label('Data')->dateTime('d/m/Y H:i'),
                TextColumn::make('transaction.source')->label('Origem')->badge()
                    ->formatStateUsing(fn (string $state): string => $state === PaymentTransaction::SOURCE_EXTERNAL ? 'Externo (verificado)' : 'BomTrato'),
                TextColumn::make('transaction.type')->label('Tipo')->badge()
                    ->formatStateUsing(fn (string $state): string => $state === PaymentTransaction::TYPE_REFUND ? 'Estorno' : 'Pagamento')
                    ->color(fn (string $state): string => $state === PaymentTransaction::TYPE_REFUND ? 'danger' : 'success'),
                TextColumn::make('amount_cents')->label('Valor')
                    ->formatStateUsing(fn (int $state): string => 'R$ '.number_format($state / 100, 2, ',', '.')),
                TextColumn::make('target')->label('Aplicado em')
                    ->state(fn (PaymentAllocation $r): string => match (true) {
                        $r->agreementInstallment !== null => $r->agreementInstallment->isEntry()
                            ? 'Entrada do acordo'
                            : "Parcela {$r->agreementInstallment->installment_number} do acordo",
                        $r->debtInstallment !== null => "Parcela original {$r->debtInstallment->installment_number}",
                        default => 'Total da dívida',
                    }),
                TextColumn::make('transaction.status')->label('Situação')
                    ->formatStateUsing(fn (string $state): string => $state === PaymentTransaction::STATUS_SETTLED ? 'Liquidado' : 'Confirmado'),
            ]);
    }
}
