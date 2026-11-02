<?php

namespace Tests\Feature;

use App\Models\Advisor;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\AdvisorAndUserSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdvisorAndUserRolesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(AdvisorAndUserSeeder::class);
    }

    /**
     * Verifica que existan exactamente los 4 roles definitivos.
     */
    public function test_four_official_roles_exist(): void
    {
        $this->assertDatabaseCount('roles', 4);

        $expectedRoles = [
            'administrador',
            'supervisor',
            'analista',
            'asesor',
        ];

        foreach ($expectedRoles as $roleName) {
            $this->assertDatabaseHas('roles', ['name' => $roleName]);
        }
    }

    /**
     * Verifica los 4 usuarios demostrativos y sus credenciales seguras.
     */
    public function test_demo_users_and_credentials(): void
    {
        $demoUsers = [
            'admin@escall.pe' => Role::ADMIN,
            'supervisor@escall.pe' => Role::SUPERVISOR,
            'analista@escall.pe' => Role::ANALYST,
            'asesor@escall.pe' => Role::ADVISOR,
        ];

        foreach ($demoUsers as $email => $expectedRole) {
            $user = User::where('email', $email)->first();
            $this->assertNotNull($user, "El usuario {$email} debe existir.");
            $this->assertSame($expectedRole, $user->role->name);
            $this->assertTrue(Hash::check('Demo2026*', $user->password), "La contraseña para {$email} debe coincidir con Demo2026*");
        }
    }

    /**
     * Verifica que el usuario Asesor esté correctamente vinculado a un asesor de la cartera.
     */
    public function test_advisor_user_is_linked_to_advisor_profile(): void
    {
        $advisorUser = User::where('email', 'asesor@escall.pe')->first();
        $this->assertNotNull($advisorUser);
        $this->assertTrue($advisorUser->isAdvisor());
        $this->assertFalse($advisorUser->isAdmin());
        $this->assertNotNull($advisorUser->advisor_id);

        $advisor = $advisorUser->advisor;
        $this->assertInstanceOf(Advisor::class, $advisor);
        $this->assertSame('Juan Perez', $advisor->name);
    }

    /**
     * Verifica los 10 asesores ficticios de la operación.
     */
    public function test_ten_advisors_exist(): void
    {
        $this->assertDatabaseCount('advisors', 10);
        $this->assertDatabaseHas('advisors', ['name' => 'Juan Perez', 'code' => 'ADV-001']);
        $this->assertDatabaseHas('advisors', ['name' => 'Maria Rodriguez', 'code' => 'ADV-002']);
    }
}
