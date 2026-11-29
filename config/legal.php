<?php

/*
 * Legal escalation settings (Phase 9).
 *
 * These are operational defaults for the team to adjust, NOT legal rules:
 * the document requirements for a notice and the approval roles are still
 * open items pending legal review (see BOMTRATO_AGENT_CONTEXT.md §3.4).
 */
return [

    // Documents that must be checked before an extrajudicial notice can be sent.
    'notice_checklist' => [
        'enrollment_contract' => 'Contrato de matrícula / prestação de serviços',
        'debt_statement' => 'Demonstrativo atualizado do débito',
        'guardian_identification' => 'Identificação do responsável financeiro',
        'guardian_address' => 'Endereço de entrega confirmado',
    ],

    'delivery_methods' => [
        'mail_ar' => 'Correios com AR',
        'registry_office' => 'Cartório de títulos e documentos',
        'email' => 'E-mail',
        'hand_delivery' => 'Entrega em mãos',
    ],

    // Who may approve a Serasa negativation or a judicial filing. Requester
    // and approver must always be different people (separation of duties).
    'approver_roles' => ['super_admin', 'superadmin', 'manager'],

    // Who works legal cases at all (view and operate).
    'roles' => ['super_admin', 'superadmin', 'manager', 'legal'],

    // Legal Workspace: how far ahead deadlines count as "expiring".
    'deadline_window_days' => 7,
];
