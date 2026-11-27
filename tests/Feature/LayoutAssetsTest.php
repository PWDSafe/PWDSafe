<?php

namespace Tests\Feature;

use App\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Tests\TestCase;

class LayoutAssetsTest extends TestCase
{
    use DatabaseMigrations;

    public function testMasterLayoutDoesNotLoadExternalFonts(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertDontSee('rsms.me', false)
            ->assertDontSee('fonts.googleapis.com', false);
    }

    public function testVaultLayoutDoesNotLoadExternalFonts(): void
    {
        User::registerUser('some@email.com', 'password');
        $user = User::firstOrFail();
        $this->actingAs($user);
        $this->setupVaultSessionForUser($user, 'password');

        $this->get('/groups/' . $user->primarygroup)
            ->assertOk()
            ->assertDontSee('rsms.me', false)
            ->assertDontSee('fonts.googleapis.com', false);
    }
}
