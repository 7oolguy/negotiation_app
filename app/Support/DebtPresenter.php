<?php

namespace App\Support;

use App\Models\Debt;

/** Display rules for a case shared by web-app screens (labels and badge tones). */
class DebtPresenter
{
    public const NEGOTIATION_LABELS = ['negotiating' => 'Em negociação', 'agreed' => 'Em acordo'];

    /**
     * Status badges for staff: the situation when the case is not moving,
     * otherwise its stage, plus the negotiation state when there is one.
     *
     * @return list<array{label: string, tone: string}>
     */
    public static function badges(Debt $debt): array
    {
        $badges = [match ($debt->situation) {
            Debt::SITUATION_SETTLED => ['label' => 'Quitado', 'tone' => 'success'],
            Debt::SITUATION_CLOSED => ['label' => 'Encerrado', 'tone' => 'neutral'],
            Debt::SITUATION_SUSPENDED => ['label' => 'Suspenso', 'tone' => 'warning'],
            default => ['label' => Debt::STAGES[$debt->stage] ?? $debt->stage, 'tone' => 'neutral'],
        }];

        if (! $debt->isFinished() && ($negotiation = $debt->negotiationState())) {
            $badges[] = ['label' => self::NEGOTIATION_LABELS[$negotiation], 'tone' => $negotiation === 'agreed' ? 'success' : 'neutral'];
        }

        return $badges;
    }

    /** "Contestado pelo responsável" while suspended, else null. */
    public static function suspensionLabel(Debt $debt): ?string
    {
        return $debt->isSuspended() ? (Debt::SUSPENSION_REASONS[$debt->suspension_reason] ?? 'Motivo não informado') : null;
    }

    /** Plain labels the school sees: no internal stages, only what matters to it. */
    public const PORTAL_LABELS = [
        'checking' => 'Em conferência',
        'collecting' => 'Em cobrança',
        'agreed' => 'Em acordo',
        'legal' => 'Jurídico',
        'paid' => 'Pago',
        'closed' => 'Encerrado',
    ];

    /** @return array{key: string, label: string, tone: string} */
    public static function portalStatus(Debt $debt): array
    {
        $key = match (true) {
            $debt->situation === Debt::SITUATION_SETTLED => 'paid',
            $debt->situation === Debt::SITUATION_CLOSED => 'closed',
            // Suspension means a check with the school, same as the initial conferência.
            $debt->isSuspended(), $debt->stage === Debt::STAGE_VERIFICATION => 'checking',
            $debt->negotiationState() === 'agreed' => 'agreed',
            Debt::stageIndex($debt->stage) >= Debt::stageIndex(Debt::STAGE_SERASA) => 'legal',
            default => 'collecting',
        };

        return [
            'key' => $key,
            'label' => self::PORTAL_LABELS[$key],
            'tone' => match ($key) {
                'paid' => 'success',
                'checking' => 'warning',
                default => 'neutral',
            },
        ];
    }
}
