<?php

namespace App\Services;

class PermissionRegistry
{
    public const ROLES = ['super_admin', 'management', 'sales', 'finance', 'operations', 'hr', 'support'];
    private const LEGACY_RESOURCES = ['clients','exhibitions','booths','sponsorship_packages','deals','payment_schedules','payments','invoices','commissions','proposals','tasks','meetings','employees','documents','tickets','channels','messages','users'];

    public function all(): array
    {
        $registry = [];
        foreach (['fiscal_view','fiscal_prepare','fiscal_approve','fiscal_sign','fiscal_submit','evidence_view','evidence_upload','evidence_review','expenses_view','expenses_prepare','expenses_approve','expenses_post','expenses_pay','expenses_reverse','documents_view','documents_issue','lifecycle_view','lifecycle_prepare','lifecycle_approve','lifecycle_post','lifecycle_reverse','lifecycle_pay','close_view','close_prepare','close_approve','recognition_view','recognition_prepare','recognition_approve','recognition_post','recognition_reverse','bank_view','bank_prepare','bank_match','bank_approve','reports_export','reports_view','payroll_enroll','payroll_correct','payroll_return','payroll_view','payroll_prepare','payroll_approve','payroll_post','payroll_pay','budgets_view','budgets_prepare','budgets_approve','budgets_post','purchases_view','purchases_prepare','purchases_approve','purchases_pay','purchases_post','view', 'view_all', 'prepare', 'approve', 'post', 'reverse', 'period_lock', 'period_reopen', 'policy_approve', 'configure', 'organization', 'sales_prepare', 'sales_approve', 'fx_view', 'fx_prepare', 'fx_approve', 'fx_post', 'cutover_view', 'cutover_prepare', 'cutover_review', 'cutover_post', 'customer_cutover_view', 'customer_cutover_prepare', 'customer_cutover_approve', 'customer_cutover_post', 'commission_cutover_view', 'commission_cutover_prepare', 'commission_cutover_approve', 'commission_cutover_post'] as $action) {
            $registry['accounting.'.$action] = $this->entry('Finance & Accounting', ucfirst(str_replace('_', ' ', $action)),
                in_array($action, ['configure', 'view_all'], true) ? ['super_admin'] : ['super_admin', 'management', 'finance'], $action === 'configure');
        }
        foreach (config('crm.resources') as $resource => $config) {
            foreach (['view', 'create', 'edit', 'delete', 'export'] as $action) {
                $roles = [];
                foreach (self::ROLES as $role) {
                    if (!in_array($resource, self::LEGACY_RESOURCES, true)) continue;
                    $write = !in_array($action, ['view', 'export']);
                    if ($role === 'super_admin' || ($role === 'management' && !in_array($resource, ['users', 'employees']))
                        || in_array($resource, ($write ? CrmService::WRITE : CrmService::READ)[$role] ?? [])) $roles[] = $role;
                }
                $registry[$resource.'.'.$action] = $this->entry($config['title'], ucfirst($action), $roles, $resource === 'users' && !in_array($action, ['view', 'export']));
            }
        }
        $definitions = [
            'dashboard.view' => ['Overview', 'View dashboard', self::ROLES],
            'advanced.view' => ['Overview', 'View advanced workspace', ['super_admin', 'management']],
            'dashboard.export' => ['Overview', 'Export dashboard', self::ROLES],
            'dashboard.financial_view' => ['Overview', 'View financial totals', ['super_admin', 'management', 'finance', 'sales']],
            'finance.view' => ['Finance', 'View finance report', ['super_admin', 'management', 'finance']],
            'finance.export' => ['Finance', 'Export finance report', ['super_admin', 'management', 'finance']],
            'profitability.view' => ['Finance', 'View exhibition contribution', ['super_admin', 'management', 'finance']],
            'profitability.export' => ['Finance', 'Export exhibition contribution', ['super_admin', 'management', 'finance']],
            'expenses.view' => ['Finance', 'View expenses', ['super_admin', 'management', 'finance']],
            'expenses.create' => ['Finance', 'Record expenses', ['super_admin', 'management', 'finance']],
            'collections.view' => ['Finance', 'View collections', ['super_admin', 'management', 'finance']],
            'collections.assign' => ['Finance', 'Assign collection follow-up', ['super_admin', 'management', 'finance']],
            'collections.export' => ['Finance', 'Export collections', ['super_admin', 'management', 'finance']],
            'audit.view' => ['Administration', 'View authorized audit history', ['super_admin', 'management']],
            'audit.export' => ['Administration', 'Export authorized audit history', ['super_admin', 'management']],
            'reminders.view' => ['Operations', 'View reminders', self::ROLES],
            'reminders.create' => ['Operations', 'Schedule reminders', self::ROLES],
            'reminders.cancel' => ['Operations', 'Cancel permitted reminders', self::ROLES],
            'reminders.manage_all' => ['Operations', 'Manage others’ reminders', ['super_admin', 'management']],
            'organization.records.view' => ['Operations', 'View owned unscoped internal work', self::ROLES],
            'financial.fields.view' => ['Finance', 'View financial fields in authorized records', ['super_admin', 'management', 'sales', 'finance', 'operations', 'support']],
            'workflow.manage_all.view' => ['Approvals', 'View others’ permitted requests', ['super_admin', 'management', 'finance']],
            'clients.shared.edit' => ['Clients', 'Change contacts shared with other exhibitions', ['super_admin']],
            'users.manage' => ['Administration', 'Manage staff accounts', ['super_admin'], true],
            'users.sensitive.view' => ['Administration', 'View private staff account fields', ['super_admin'], true],
            'permissions.manage' => ['Administration', 'Manage permission overrides', ['super_admin'], true],
            'exhibitions.manage_access' => ['Administration', 'Manage exhibition memberships', ['super_admin'], true],
            'system.settings' => ['Administration', 'Manage system settings', ['super_admin'], true],
            'system.diagnostics' => ['Administration', 'View global diagnostics', ['super_admin'], true],
            'system.backup' => ['Administration', 'Run and inspect backups', ['super_admin'], true],
            'system.reminders' => ['Administration', 'Run reminder dispatcher', ['super_admin'], true],
        ];
        foreach ($definitions as $key => $definition) $registry[$key] = $this->entry(...$definition);
        foreach (['view', 'draft', 'approve', 'progress', 'verify'] as $action) {
            $roles = in_array($action, ['approve', 'verify'], true)
                ? ['super_admin', 'management'] : ['super_admin', 'management', 'operations'];
            $registry['sponsor_delivery.'.$action] = $this->entry('Sponsorship Deliverables', ucfirst($action), $roles);
        }
        foreach (['upload', 'download', 'delete'] as $action) {
            $roles = $registry['documents.'.($action === 'download' ? 'view' : 'edit')]['roles'];
            $registry['documents.attachments.'.$action] = $this->entry('Documents', ucfirst($action).' private attachments', $roles);
        }
        foreach (['booths.layout.edit', 'booths.reserve'] as $key) $registry[$key] = $this->entry('Booths', $key === 'booths.reserve' ? 'Set reservation expiry' : 'Position booths', $registry['booths.edit']['roles']);
        $registry['clients.import'] = $this->entry('Clients', 'Import clients', $registry['clients.create']['roles']);
        $registry['deals.pricing.edit'] = $this->entry('Deals', 'Change deal pricing and rates', $registry['deals.edit']['roles']);
        foreach (['deals', 'booths', 'sponsorship_packages', ...config('authorization.standalone_resources')] as $resource) {
            $registry[$resource.'.reassign'] = $this->entry(config('crm.resources.'.$resource.'.title'), 'Change exhibition ownership', $registry[$resource.'.edit']['roles']);
        }
        foreach (['approve', 'pay'] as $action) $registry['commissions.'.$action] = $this->entry('Commissions', ucfirst($action).' commissions', $registry['commissions.edit']['roles']);
        if (config('commission_ledger.enabled')) $registry['commissions.view']['roles'][] = 'sales';
        $registry['commissions.view_all'] = $this->entry('Commissions', 'View other employees’ compensation', ['super_admin', 'management', 'finance']);
        foreach (['request', 'review', 'pay', 'recover', 'adjust'] as $action) {
            $roles = in_array($action, ['review', 'adjust'], true) ? ['super_admin', 'management'] : ['super_admin', 'management', 'finance'];
            $registry['commissions.ledger.'.$action] = $this->entry('Commissions', ucfirst($action).' receipt-linked commission commands', $roles);
        }
        foreach (['view', 'edit'] as $action) $registry['employees.salary.'.$action] = $this->entry('HR & Team', ucfirst($action).' salary fields', $registry['employees.'.$action]['roles']);
        foreach (WorkflowService::KINDS as $kind) {
            $financial = in_array($kind, ['refund', 'receipt_reversal', 'credit_note', 'commission_recovery']);
            $registry['workflow.'.$kind.'.request'] = $this->entry('Approvals', 'Request '.str_replace('_', ' ', $kind), $financial ? ['super_admin', 'management', 'finance'] : ['super_admin', 'management', 'sales']);
            $registry['workflow.'.$kind.'.view'] = $this->entry('Approvals', 'View '.str_replace('_', ' ', $kind), $financial ? ['super_admin', 'management', 'finance'] : $registry['deals.view']['roles']);
            $registry['workflow.'.$kind.'.approve'] = $this->entry('Approvals', 'Review '.str_replace('_', ' ', $kind), ['super_admin', 'management']);
        }
        foreach (['request','approve'] as $action) {
            $registry['workflow.commission_rate.'.$action]['roles'] = ['super_admin','finance'];
        }
        $registry['workflow.view'] = $this->entry('Approvals', 'View permitted approval requests', $registry['deals.view']['roles']);
        foreach (['payments.delete', 'invoices.delete', 'commissions.delete', 'commissions.create'] as $key) {
            $registry[$key]['unavailable_reason'] = str_ends_with($key, '.delete') ? 'Financial records require reviewed corrections and cannot be deleted.' : 'Commissions are generated by deals and cannot be created manually.';
        }
        $registry['payments.edit']['unavailable_reason'] = 'Receipts are immutable. Request a reversal and record a corrected receipt.';
        $families = array_unique(array_column(config('cms_contract.resources'), 'family'));
        $registry['website.view'] = [...$this->entry('Website Management', 'View permitted websites', ['super_admin']), 'feature'=>'website_cms'];
        foreach ($families as $family) {
            foreach (['view','create','edit','delete','publish'] as $action) {
                $registry[$family.'.'.$action] = [...$this->entry('Website '.ucfirst($family), ucfirst($action), ['super_admin']), 'feature'=>'website_cms'];
            }
        }
        $registry['media.upload'] = [...$this->entry('Website Media', 'Upload public images', ['super_admin']), 'feature'=>'website_cms'];
        foreach (['submissions'=>['view','assign','manage','activity','export','review_duplicates'], 'buyers'=>['view','assign','review','approve','activity','export','review_duplicates'], 'visitors'=>['view','assign','manage','activity','export','review_duplicates'], 'leads'=>['qualify','convert'], 'registrations'=>['configure','deliveries','replay']] as $family=>$actions) {
            foreach ($actions as $action) {
                $registry[$family.'.'.$action] = [...$this->entry('Registrations '.ucfirst($family), ucfirst(str_replace('_',' ',$action)), ['super_admin']), 'feature'=>'intake'];
            }
        }
        foreach (['gate.scan','gate.manual','gate.reenter','tickets.manage'] as $action) {
            $registry['visitors.'.$action] = [...$this->entry('Visitor tickets and gate', ucfirst($action), ['super_admin']), 'feature'=>'intake'];
        }
        foreach (['view','reconcile','export'] as $action) {
            $registry['visitors.attendance.'.$action] = [...$this->entry('Visitor attendance', ucfirst($action), ['super_admin']), 'feature'=>'intake'];
        }
        foreach (['view','programs.manage','profiles.manage','buyers.view','buyers.manage','participations.confirm','qualifications.review','qualifications.approve','concierge.manage','matches.view','matches.manage','matches.approve','meetings.view','meetings.schedule','meetings.manage','results.view','results.manage','export'] as $action) {
            $registry['b2b.'.$action] = [...$this->entry('B2B Management', ucfirst(str_replace('.', ' ', $action)), ['super_admin']), 'feature'=>'b2b'];
        }
        foreach (['readiness.view','readiness.configure','readiness.review','readiness.handover'] as $action) {
            $registry['b2b.'.$action] = [...$this->entry('Exhibitor Operations', $action, ['super_admin']), 'feature'=>'b2b'];
        }
        foreach (['hosted.view','hosted.nominate','hosted.approve','hosted.revoke','onsite.view','onsite.attendance','onsite.start','onsite.complete','onsite.publish'] as $action) {
            $registry['b2b.'.$action] = [...$this->entry('Hosted & On-site B2B', $action, ['super_admin']), 'feature'=>'b2b'];
        }
        foreach(['users.view','invitations.manage','access.revoke','profiles.review','requests.manage','audit.view'] as $action){
            $registry['b2b.portal.'.$action]=[...$this->entry('Participant Portals',$action,['super_admin']),'feature'=>'b2b'];
        }
        $registry['b2b.portal.accounts.deactivate']=[...$this->entry('Participant Portals','Deactivate an external identity globally',['super_admin'],true),'feature'=>'b2b'];
        return $registry;
    }

    private function entry(string $group, string $label, array $roles, bool $protected = false): array
    {
        return compact('group', 'label', 'roles', 'protected');
    }
}
