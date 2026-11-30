<?php

namespace App\Filament\Resources\SchoolPaymentAccounts;

use App\Filament\Resources\SchoolPaymentAccounts\Pages\CreateSchoolPaymentAccount;
use App\Filament\Resources\SchoolPaymentAccounts\Pages\EditSchoolPaymentAccount;
use App\Filament\Resources\SchoolPaymentAccounts\Pages\ListSchoolPaymentAccounts;
use App\Models\SchoolPaymentAccount;
use App\Services\AuditLogger;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

/**
 * School/mantenedora beneficiary accounts at the PSP. Editing who receives
 * the money resets the verification (see SchoolPaymentAccount::booted).
 */
class SchoolPaymentAccountResource extends Resource
{
    protected static ?string $model = SchoolPaymentAccount::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::BuildingLibrary;

    protected static string|UnitEnum|null $navigationGroup = 'Comercial';

    protected static ?int $navigationSort = 2;

    protected static ?string $modelLabel = 'Conta recebedora';

    protected static ?string $pluralModelLabel = 'Contas recebedoras';

    // Keep pt-BR casing (Filament would title-case it).
    protected static bool $hasTitleCaseModelLabel = false;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            Select::make('legal_entity_id')
                ->label('Mantenedora')
                ->relationship('legalEntity', 'legal_name')
                ->searchable()->preload()
                ->required(fn (Get $get): bool => blank($get('school_id'))),
            Select::make('school_id')
                ->label('Escola (vazio = todas da mantenedora)')
                ->relationship('school', 'name')
                ->searchable()->preload()
                ->live(), // re-evaluates whether Mantenedora is required
            Select::make('provider')
                ->label('Provedor')
                ->options(fn (): array => collect(array_keys(config('payments.providers')))->mapWithKeys(fn ($k) => [$k => $k])->all())
                ->default(config('payments.default'))
                ->required(),
            TextInput::make('provider_account_ref')
                ->label('ID da conta no provedor'),
            TextInput::make('beneficiary_name')
                ->label('Beneficiário (razão social)')
                ->required(),
            TextInput::make('beneficiary_document')
                ->label('CNPJ do beneficiário')
                ->mask('99.999.999/9999-99')
                ->stripCharacters(['.', '/', '-'])
                ->length(14)
                ->required(),
            Textarea::make('notes')->label('Observações')->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('beneficiary_name')->label('Beneficiário')->searchable()
                    ->description(fn (SchoolPaymentAccount $r): string => $r->school?->name ?? 'Todas as escolas de '.($r->legalEntity?->legal_name ?? '—')),
                TextColumn::make('beneficiary_document')->label('CNPJ')
                    ->formatStateUsing(fn (string $state): string => strlen($state) === 14
                        ? vsprintf('%s.%s.%s/%s-%s', [substr($state, 0, 2), substr($state, 2, 3), substr($state, 5, 3), substr($state, 8, 4), substr($state, 12, 2)])
                        : $state),
                TextColumn::make('provider')->label('Provedor')->badge(),
                TextColumn::make('verification_status')->label('Verificação')->badge()
                    ->formatStateUsing(fn (string $state): string => SchoolPaymentAccount::STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        SchoolPaymentAccount::STATUS_VERIFIED => 'success',
                        SchoolPaymentAccount::STATUS_PENDING => 'warning',
                        default => 'danger',
                    }),
                TextColumn::make('verified_at')->label('Verificada em')->dateTime('d/m/Y H:i')->placeholder('—'),
            ])
            ->recordActions([
                self::statusAction('verify', 'Verificar', SchoolPaymentAccount::STATUS_VERIFIED, Heroicon::CheckBadge, 'success'),
                self::statusAction('reject', 'Reprovar', SchoolPaymentAccount::STATUS_REJECTED, Heroicon::NoSymbol, 'danger'),
                self::statusAction('suspend', 'Suspender', SchoolPaymentAccount::STATUS_SUSPENDED, Heroicon::PauseCircle, 'warning'),
                EditAction::make(),
            ]);
    }

    /** Verification decision, recorded with reviewer and reason. */
    private static function statusAction(string $name, string $label, string $status, Heroicon $icon, string $color): Action
    {
        return Action::make($name)
            ->label($label)->icon($icon)->color($color)
            ->visible(fn (SchoolPaymentAccount $r): bool => $r->verification_status !== $status)
            ->requiresConfirmation()
            ->modalDescription($status === SchoolPaymentAccount::STATUS_VERIFIED
                ? 'Confirme que a conta pertence ao beneficiário legal da escola (documentos e titularidade conferidos).'
                : null)
            ->schema([Textarea::make('reason')->label('Justificativa')->required()->rows(2)])
            ->action(function (SchoolPaymentAccount $record, array $data) use ($status): void {
                $old = $record->verification_status;

                $record->update([
                    'verification_status' => $status,
                    'verified_by' => $status === SchoolPaymentAccount::STATUS_VERIFIED ? Auth::id() : null,
                    'verified_at' => $status === SchoolPaymentAccount::STATUS_VERIFIED ? now() : null,
                ]);

                AuditLogger::log(
                    event: 'payment_account_status_changed',
                    auditable: $record,
                    oldValues: ['verification_status' => $old],
                    newValues: ['verification_status' => $status],
                    metadata: ['reason' => $data['reason']],
                );

                Notification::make()->title('Status da conta atualizado')->success()->send();
            });
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSchoolPaymentAccounts::route('/'),
            'create' => CreateSchoolPaymentAccount::route('/create'),
            'edit' => EditSchoolPaymentAccount::route('/{record}/edit'),
        ];
    }
}
