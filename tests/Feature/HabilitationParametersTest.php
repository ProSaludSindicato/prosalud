<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\HabilitationCourseType;
use App\Models\HabilitationMinInsuredAmount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class HabilitationParametersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(\Database\Seeders\RolePermissionSeeder::class);
    }

    private function actingWith(string $permission): void
    {
        $user = User::factory()->create();
        $user->givePermissionTo($permission);

        $plainToken = 'test-plain-'.Str::random(48);
        ApiToken::query()->create([
            'user_id' => $user->id,
            'name' => 'phpunit',
            'token' => hash('sha256', $plainToken),
            'expires_at' => now()->addDay(),
        ]);
        $this->withCredentials()->withUnencryptedCookie('prosalud_auth_token', $plainToken);
    }

    public function test_manager_manages_course_types_insurers_and_amounts(): void
    {
        $this->actingWith('habilitation.manage');

        $courseId = $this->postJson('/api/admin/habilitation/course-types', [
            'name' => 'Código Fucsia', 'code' => 'FUCSIA', 'aliases' => ['Violencia sexual'], 'has_expiration' => true, 'validity_months' => 36,
        ])->assertCreated()->json('data.id');

        $this->putJson("/api/admin/habilitation/course-types/{$courseId}", [
            'name' => 'Código Fucsia', 'code' => 'FUCSIA', 'has_expiration' => true, 'validity_months' => 24,
        ])->assertOk();
        $this->assertSame(24, HabilitationCourseType::query()->find($courseId)->validity_months);

        $this->postJson('/api/admin/habilitation/course-types', ['name' => 'Otro', 'code' => 'FUCSIA', 'has_expiration' => false])
            ->assertUnprocessable()->assertJsonValidationErrors('code');

        $this->putJson("/api/admin/habilitation/course-types/{$courseId}", ['prosanet_id' => 4, 'name' => 'Código Fucsia', 'code' => 'FUCSIA', 'has_expiration' => true])->assertOk();
        $this->postJson('/api/admin/habilitation/course-types', ['prosanet_id' => 4, 'name' => 'Duplicado', 'code' => 'DUP', 'has_expiration' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('prosanet_id');

        $this->postJson('/api/admin/habilitation/insurers', ['name' => 'Mapfre'])->assertCreated();
        $amountId = $this->postJson('/api/admin/habilitation/min-insured-amounts', ['process' => 'JEFE', 'min_amount' => 600_000_000])
            ->assertCreated()->json('data.id');
        $this->deleteJson("/api/admin/habilitation/min-insured-amounts/{$amountId}")->assertOk();
        $this->assertSame(0, HabilitationMinInsuredAmount::query()->count());

        $this->getJson('/api/admin/habilitation/parameters')
            ->assertOk()
            ->assertJsonCount(1, 'data.course_types')
            ->assertJsonCount(1, 'data.insurers');
    }

    public function test_manager_edits_hospital_aliases_and_requirement_profiles(): void
    {
        $this->seed(\Database\Seeders\HabilitationCatalogSeeder::class);
        $this->actingWith('habilitation.manage');
        $hospital = \App\Models\HabilitationHospital::query()->where('name', 'RIONEGRO')->firstOrFail();

        $this->putJson("/api/admin/habilitation/hospitals/{$hospital->id}", ['name' => 'RIONEGRO', 'aliases' => ['HSJD', 'RIONEGRO', 'SAN JUAN DE DIOS']])->assertOk();
        $profileId = $this->postJson('/api/admin/habilitation/profiles', [
            'habilitation_hospital_id' => $hospital->id,
            'name' => 'AUX ESTERILIZACION',
            'process_aliases' => ['AUXILIAR CENTRAL ESTERILIZACION'],
            'course_prosanet_ids' => [19, 22, 23],
        ])->assertCreated()->json('data.id');

        $this->assertSame('AUX ESTERILIZACION', app(\App\Services\Habilitation\HabilitationCatalogService::class)->resolveProfile('HSJDRionegro', 'AUXILIAR CENTRAL ESTERILIZACION 1')?->name);
        $this->getJson('/api/admin/habilitation/parameters')
            ->assertOk()
            ->assertJsonFragment(['id' => $profileId, 'course_prosanet_ids' => [19, 22, 23]]);

        $this->postJson('/api/admin/habilitation/profiles', ['habilitation_hospital_id' => $hospital->id, 'name' => 'AUX ESTERILIZACION'])
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->deleteJson("/api/admin/habilitation/profiles/{$profileId}")->assertOk();
    }

    public function test_viewer_cannot_change_parameters(): void
    {
        $this->actingWith('habilitation.view');

        $this->getJson('/api/admin/habilitation/parameters')->assertOk();
        $this->postJson('/api/admin/habilitation/insurers', ['name' => 'Mapfre'])->assertForbidden();
    }
}
