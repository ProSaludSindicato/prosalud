<?php

namespace App\Services\Metrics\AnnualImpact\Sections;

use App\Models\ApiToken;
use App\Models\ConvenioEmailTracking;
use App\Models\ConvenioPresidentSignBatch;
use App\Models\InventoryEntry;
use App\Models\RequestForm;
use App\Models\RequestResponse;
use App\Models\RequestStatusLog;
use App\Models\SstDeliveryRecord;
use App\Models\SstReturnRecord;
use App\Models\User;
use App\Models\WellnessDeliveryRequest;
use App\Models\WellnessRequest;
use Illuminate\Database\Eloquent\Builder;

class StaffSection extends AbstractSection
{
    public function key(): string
    {
        return 'staff';
    }

    protected function build(array $results): array
    {
        $actions = [];
        $modulesByUser = [];

        foreach ($this->actionSources() as $source) {
            if (! $this->hasTables($source['table'])) {
                continue;
            }

            $counts = $this->inPeriod($source['query'], $source['date'])
                ->whereNotNull($source['user'])
                ->selectRaw("{$source['user']} as user_id, COUNT(*) as total")
                ->groupBy($source['user'])
                ->toBase()
                ->pluck('total', 'user_id');

            foreach ($counts as $userId => $total) {
                $actions[$userId][$source['action']] = ($actions[$userId][$source['action']] ?? 0) + (int) $total;
                $modulesByUser[$userId][$source['module']] = true;
            }
        }

        $users = User::query()->with('roles:id,name')->get(['id', 'name', 'email', 'is_active', 'created_at']);
        $usersById = $users->keyBy('id');

        $ranking = collect($actions)
            ->map(fn (array $userActions, int $userId): array => [
                'user_id' => $userId,
                'name' => $usersById->get($userId)?->name ?? "Usuario #{$userId}",
                'roles' => $usersById->get($userId)?->roles->pluck('name')->implode(', ') ?? '',
                'total_actions' => array_sum($userActions),
                'modules' => array_keys($modulesByUser[$userId] ?? []),
                'actions' => $userActions,
            ])
            ->sortByDesc('total_actions')
            ->values()
            ->all();

        $activeUsers = $users->where('is_active', true)->count();

        return [
            'available' => true,
            'users_total' => $users->count(),
            'users_active' => $activeUsers,
            'staff_with_activity' => count($ranking),
            'staff_adoption_rate' => $this->percentage(count($ranking), $activeUsers),
            'users_by_role' => $users
                ->map(fn (User $user): string => $user->roles->pluck('name')->implode(', ') ?: '(sin rol)')
                ->countBy()
                ->sortDesc()
                ->all(),
            'users_created_by_month' => $this->monthly(User::query(), 'created_at'),
            'actions_by_type' => collect($actions)->reduce(function (array $carry, array $userActions): array {
                foreach ($userActions as $action => $total) {
                    $carry[$action] = ($carry[$action] ?? 0) + $total;
                }

                return $carry;
            }, []),
            'ranking' => $ranking,
            'recent_logins_30_days' => $this->hasTables('api_tokens')
                ? ApiToken::query()->where('last_used_at', '>=', now()->subDays(30))->distinct()->count('user_id')
                : null,
            'note' => 'No hay historial de inicios de sesión: los tokens se borran al cerrar sesión y una semana después de vencer. '
                .'La actividad del personal se mide por las acciones que dejan rastro en la base de datos.',
        ];
    }

    /**
     * @return list<array{table: string, query: Builder<\Illuminate\Database\Eloquent\Model>, user: string, date: string, action: string, module: string}>
     */
    private function actionSources(): array
    {
        return [
            ['table' => 'request_responses', 'query' => RequestResponse::query(), 'user' => 'responded_by', 'date' => 'created_at', 'action' => 'respuestas_a_solicitudes', 'module' => 'Solicitudes'],
            ['table' => 'request_status_logs', 'query' => RequestStatusLog::query(), 'user' => 'changed_by', 'date' => 'created_at', 'action' => 'cambios_de_estado', 'module' => 'Solicitudes'],
            ['table' => 'request_forms', 'query' => RequestForm::query(), 'user' => 'validated_by', 'date' => 'validated_at', 'action' => 'validaciones', 'module' => 'Solicitudes'],
            ['table' => 'convenio_email_tracking', 'query' => ConvenioEmailTracking::query()->real(), 'user' => 'generated_by_user_id', 'date' => 'created_at', 'action' => 'convenios_generados', 'module' => 'Convenios'],
            ['table' => 'convenio_email_tracking', 'query' => ConvenioEmailTracking::query()->real(), 'user' => 'completed_by_user_id', 'date' => 'completed_at', 'action' => 'convenios_completados', 'module' => 'Convenios'],
            ['table' => 'convenio_president_sign_batches', 'query' => ConvenioPresidentSignBatch::query(), 'user' => 'requested_by_user_id', 'date' => 'created_at', 'action' => 'lotes_firma_presidente', 'module' => 'Convenios'],
            ['table' => 'sst_delivery_records', 'query' => SstDeliveryRecord::query(), 'user' => 'delivered_by_user_id', 'date' => 'delivered_at', 'action' => 'entregas_dotacion', 'module' => 'Dotación y EPP'],
            ['table' => 'sst_return_records', 'query' => SstReturnRecord::query(), 'user' => 'received_by_user_id', 'date' => 'returned_at', 'action' => 'devoluciones_dotacion', 'module' => 'Dotación y EPP'],
            ['table' => 'wellness_delivery_requests', 'query' => WellnessDeliveryRequest::query(), 'user' => 'entregado_por_user_id', 'date' => 'updated_at', 'action' => 'entregas_bienestar', 'module' => 'Bienestar'],
            ['table' => 'wellness_requests', 'query' => WellnessRequest::query(), 'user' => 'requester_id', 'date' => 'created_at', 'action' => 'solicitudes_bienestar', 'module' => 'Bienestar'],
            ['table' => 'inventory_entries', 'query' => InventoryEntry::query(), 'user' => 'created_by_user_id', 'date' => 'received_at', 'action' => 'entradas_inventario', 'module' => 'Inventario'],
        ];
    }
}
