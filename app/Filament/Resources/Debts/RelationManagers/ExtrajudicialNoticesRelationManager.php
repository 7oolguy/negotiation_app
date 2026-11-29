<?php

namespace App\Filament\Resources\Debts\RelationManagers;

use App\Filament\Concerns\RunsLegalActions;
use App\Models\ExtrajudicialNotice;
use App\Models\User;
use App\Services\LegalEscalationService;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/** Extrajudicial notices: checklist -> send -> delivery/return -> response (legal team only). */
class ExtrajudicialNoticesRelationManager extends RelationManager
{
    use RunsLegalActions;

    protected static string $relationship = 'extrajudicialNotices';

    protected static ?string $title = 'Notificações Extrajudiciais';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return self::isLegalUser();
    }

    /** CheckboxList returns the checked keys; the service stores a key => bool map. */
    private static function checklistField(): CheckboxList
    {
        return CheckboxList::make('checked')->label('Checklist de documentos')->options(config('legal.notice_checklist'));
    }

    /** @param list<string> $checked @return array<string, bool> */
    private static function toMap(array $checked): array
    {
        return array_fill_keys($checked, true);
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')->label('Criada em')->dateTime('d/m/Y'),
                TextColumn::make('status')->label('Status')->badge()
                    ->formatStateUsing(fn (string $state): string => ExtrajudicialNotice::STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        ExtrajudicialNotice::STATUS_SENT, ExtrajudicialNotice::STATUS_DELIVERED => 'warning',
                        ExtrajudicialNotice::STATUS_RESPONDED => 'success',
                        ExtrajudicialNotice::STATUS_RETURNED => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('checklist')->label('Documentos')
                    ->state(fn (ExtrajudicialNotice $r): string => ($missing = $r->missingDocuments())
                        ? count($missing).' pendente(s)'
                        : 'Completo')
                    ->tooltip(fn (ExtrajudicialNotice $r): ?string => implode("\n", $r->missingDocuments()) ?: null),
                TextColumn::make('delivery_method')->label('Envio')->placeholder('-')
                    ->formatStateUsing(fn (?string $state): string => config('legal.delivery_methods')[$state] ?? (string) $state)
                    ->description(fn (ExtrajudicialNotice $r): ?string => $r->tracking_code),
                TextColumn::make('sent_on')->label('Enviada')->date('d/m/Y')->placeholder('-'),
                TextColumn::make('response_deadline')->label('Prazo resposta')->date('d/m/Y')->placeholder('-')
                    ->color(fn (ExtrajudicialNotice $r): ?string => in_array($r->status, ExtrajudicialNotice::AWAITING_RESPONSE, true)
                        && $r->response_deadline?->isPast() ? 'danger' : null),
                TextColumn::make('response_notes')->label('Resposta / notas')->wrap()->limit(100)
                    ->state(fn (ExtrajudicialNotice $r): ?string => $r->response_notes ?? $r->notes),
            ])
            ->headerActions([
                Action::make('draftNotice')->label('Nova notificação')->icon(Heroicon::Envelope)
                    ->visible(fn (): bool => self::isLegalUser())
                    ->schema([self::checklistField(), Textarea::make('notes')->label('Observações')->rows(2)])
                    ->action(fn (array $data) => $this->runLegal(
                        fn (LegalEscalationService $s, User $u) => $s->draftNotice($this->getOwnerRecord(), self::toMap($data['checked'] ?? []), $u, $data['notes'] ?? null),
                        'Rascunho criado',
                    )),
            ])
            ->recordActions([
                Action::make('document')->label('Notificação')->icon(Heroicon::PaperClip)
                    ->visible(fn (ExtrajudicialNotice $r): bool => filled($r->notice_path))
                    ->url(fn (ExtrajudicialNotice $r): string => route('legal.notice-document', $r))
                    ->openUrlInNewTab(),
                Action::make('checklist')->label('Checklist')->icon(Heroicon::ClipboardDocumentCheck)
                    ->visible(fn (ExtrajudicialNotice $r): bool => $r->status === ExtrajudicialNotice::STATUS_DRAFT && self::isLegalUser())
                    ->fillForm(fn (ExtrajudicialNotice $r): array => ['checked' => array_keys(array_filter($r->document_checklist ?? []))])
                    ->schema([self::checklistField()])
                    ->action(fn (ExtrajudicialNotice $record, array $data) => $this->runLegal(
                        fn (LegalEscalationService $s, User $u) => $s->updateNoticeChecklist($record, self::toMap($data['checked'] ?? []), $u),
                        'Checklist atualizado',
                    )),
                Action::make('send')->label('Registrar envio')->icon(Heroicon::PaperAirplane)->color('warning')
                    ->visible(fn (ExtrajudicialNotice $r): bool => $r->status === ExtrajudicialNotice::STATUS_DRAFT && self::isLegalUser())
                    ->modalDescription('O texto da notificação é de responsabilidade do jurídico: anexe o documento efetivamente enviado.')
                    ->schema([
                        FileUpload::make('notice_path')->label('Notificação enviada (disco privado)')
                            ->disk('private')->directory('legal/notices')->visibility('private')
                            ->storeFileNamesIn('notice_original_name')->required(),
                        Select::make('delivery_method')->label('Meio de envio')->options(config('legal.delivery_methods'))->required(),
                        TextInput::make('tracking_code')->label('Código de rastreio / protocolo'),
                        DatePicker::make('sent_on')->label('Data do envio')->maxDate(now())->default(now())->required(),
                        DatePicker::make('response_deadline')->label('Prazo para resposta')->required(),
                    ])
                    ->action(fn (ExtrajudicialNotice $record, array $data) => $this->runLegal(
                        fn (LegalEscalationService $s, User $u) => $s->sendNotice($record, $data, $u),
                        'Envio registrado',
                    )),
                Action::make('delivered')->label('Entregue')->icon(Heroicon::Inbox)->color('success')
                    ->visible(fn (ExtrajudicialNotice $r): bool => $r->status === ExtrajudicialNotice::STATUS_SENT && self::isLegalUser())
                    ->schema([DatePicker::make('delivered_on')->label('Data da entrega')->maxDate(now())->default(now())->required()])
                    ->action(fn (ExtrajudicialNotice $record, array $data) => $this->runLegal(
                        fn (LegalEscalationService $s, User $u) => $s->markNoticeDelivered($record, CarbonImmutable::parse($data['delivered_on']), $u),
                        'Entrega registrada',
                    )),
                Action::make('returned')->label('Devolvida')->icon(Heroicon::ArrowUturnLeft)->color('danger')
                    ->visible(fn (ExtrajudicialNotice $r): bool => $r->status === ExtrajudicialNotice::STATUS_SENT && self::isLegalUser())
                    ->schema([Textarea::make('reason')->label('Motivo da devolução')->required()->rows(2)])
                    ->action(fn (ExtrajudicialNotice $record, array $data) => $this->runLegal(
                        fn (LegalEscalationService $s, User $u) => $s->markNoticeReturned($record, $data['reason'], $u),
                        'Devolução registrada',
                    )),
                Action::make('response')->label('Registrar resposta')->icon(Heroicon::ChatBubbleLeftRight)
                    ->visible(fn (ExtrajudicialNotice $r): bool => in_array($r->status, ExtrajudicialNotice::AWAITING_RESPONSE, true) && self::isLegalUser())
                    ->schema([
                        DatePicker::make('responded_on')->label('Data da resposta')->maxDate(now())->default(now())->required(),
                        Textarea::make('response_notes')->label('Resposta')->required()->rows(3),
                    ])
                    ->action(fn (ExtrajudicialNotice $record, array $data) => $this->runLegal(
                        fn (LegalEscalationService $s, User $u) => $s->registerNoticeResponse($record, CarbonImmutable::parse($data['responded_on']), $data['response_notes'], $u),
                        'Resposta registrada',
                    )),
                Action::make('cancel')->label('Cancelar')->icon(Heroicon::XMark)->color('gray')
                    ->visible(fn (ExtrajudicialNotice $r): bool => $r->status === ExtrajudicialNotice::STATUS_DRAFT && self::isLegalUser())
                    ->schema([Textarea::make('reason')->label('Motivo')->required()->rows(2)])
                    ->action(fn (ExtrajudicialNotice $record, array $data) => $this->runLegal(
                        fn (LegalEscalationService $s, User $u) => $s->cancelNotice($record, $data['reason'], $u),
                        'Rascunho cancelado',
                    )),
            ])
            ->emptyStateHeading('Sem notificações');
    }
}
