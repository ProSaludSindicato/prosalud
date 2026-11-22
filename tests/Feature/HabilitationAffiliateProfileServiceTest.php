<?php

namespace Tests\Feature;

use App\Models\HabilitationAffiliateSnapshot;
use App\Services\AfiliadoService;
use App\Services\Habilitation\HabilitationAffiliateProfileService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HabilitationAffiliateProfileServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_uses_the_synced_snapshot_without_calling_prosanet(): void
    {
        HabilitationAffiliateSnapshot::factory()->create(['document_number' => '1234567', 'email' => 'snapshot@example.com']);
        $this->mock(AfiliadoService::class)->shouldNotReceive('getAfiliadoBasicWithConvenios');

        $profile = app(HabilitationAffiliateProfileService::class)->resolve('CC', '1234567');

        $this->assertSame('snapshot@example.com', $profile['email']);
        $this->assertSame('HMFS - BELLO', $profile['hospital']);
    }

    public function test_queries_prosanet_when_the_snapshot_has_no_email(): void
    {
        HabilitationAffiliateSnapshot::factory()->create(['document_number' => '1234567', 'email' => null]);
        $this->mock(AfiliadoService::class)->shouldReceive('getAfiliadoBasicWithConvenios')->once()->andReturn([
            'nombres' => 'MARIA',
            'apellidos' => 'PEREZ',
            'correo_personal' => 'maria@example.com',
            'convenios' => [['estado' => 'Activo', 'proceso' => 'BACTERIOLOGO', 'cliente' => 'HLM - GRUPO 1']],
        ]);

        $profile = app(HabilitationAffiliateProfileService::class)->resolve('CC', '1234567');

        $this->assertSame('maria@example.com', $profile['email']);
        $this->assertSame('MARIA PEREZ', $profile['full_name']);
        $this->assertSame('BACTERIOLOGO', $profile['process']);
    }

    public function test_falls_back_to_the_snapshot_when_prosanet_is_unavailable(): void
    {
        HabilitationAffiliateSnapshot::factory()->create(['document_number' => '1234567', 'email' => null, 'full_name' => 'MARIA PEREZ']);
        $this->mock(AfiliadoService::class)->shouldReceive('getAfiliadoBasicWithConvenios')->andReturn(false);

        $profile = app(HabilitationAffiliateProfileService::class)->resolve('CC', '1234567');

        $this->assertNull($profile['email']);
        $this->assertSame('MARIA PEREZ', $profile['full_name']);
    }
}
