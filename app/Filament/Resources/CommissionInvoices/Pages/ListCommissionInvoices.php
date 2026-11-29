<?php

namespace App\Filament\Resources\CommissionInvoices\Pages;

use App\Filament\Resources\CommissionInvoices\CommissionInvoiceResource;
use App\Models\School;
use App\Models\User;
use App\Services\MonthlyClosingService;
use Carbon\CarbonImmutable;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;

class ListCommissionInvoices extends ListRecords
{
    protected static string $resource = CommissionInvoiceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('closeMonth')
                ->label('Fechar Mês')
                ->icon(Heroicon::LockClosed)
                ->modalDescription('Gera a fatura com os lançamentos ainda não faturados até o fim do mês. Comissões contestadas ficam retidas. Repetir o fechamento devolve a mesma fatura.')
                ->schema([
                    Select::make('school_id')
                        ->label('Escola')
                        ->options(fn (): array => School::query()->orderBy('name')->pluck('name', 'id')->all())
                        ->searchable()
                        ->required(),
                    Select::make('month')
                        ->label('Competência')
                        // Only months that have already ended can be closed.
                        ->options(fn (): array => collect(range(1, 12))
                            ->map(fn (int $i) => CarbonImmutable::today()->startOfMonth()->subMonthsNoOverflow($i))
                            ->mapWithKeys(fn (CarbonImmutable $m): array => [$m->toDateString() => $m->format('m/Y')])
                            ->all())
                        ->default(CarbonImmutable::today()->startOfMonth()->subMonthNoOverflow()->toDateString())
                        ->required(),
                ])
                ->action(function (array $data): void {
                    $user = Auth::user();
                    abort_unless($user instanceof User, 403);

                    try {
                        $invoice = app(MonthlyClosingService::class)->close(
                            School::findOrFail($data['school_id']),
                            CarbonImmutable::parse($data['month']),
                            $user,
                        );

                        $invoice === null
                            ? Notification::make()->title('Nada a faturar')->body('Não há lançamentos liberados até o fim desse mês.')->info()->send()
                            : Notification::make()->title('Mês fechado')->body('Fatura #'.$invoice->id.' gerada.')->success()->send();
                    } catch (DomainException $e) {
                        Notification::make()->title('Fechamento bloqueado')->body($e->getMessage())->danger()->send();
                    }
                }),
        ];
    }
}
