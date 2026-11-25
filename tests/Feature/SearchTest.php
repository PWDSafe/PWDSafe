<?php

namespace Tests\Feature;

use App\Group;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Tests\TestCase;

class SearchTest extends TestCase
{
    use DatabaseMigrations;

    private \App\User $user;

    public function setUp(): void
    {
        parent::setUp();
        \App\User::registerUser('some@email.com', 'password');
        $this->user = \App\User::first();
        $this->actingAs($this->user);
        $this->setupVaultSessionForUser($this->user, 'password');
    }

    public function testSearchingShouldReturnEmptyPage(): void
    {
        $this->get('/search/something')
            ->assertOk()
            ->assertSee('No credentials found');
    }

    public function testSearchByPost(): void
    {
        $this->post('/search', ['search' => 'Something'])
            ->assertRedirect('/search/Something');
    }

    public function testSearchingOneItem(): void
    {
        $this->post("/groups/{$this->user->primarygroup}/add", [
            'name' => 'Site1',
            'user' => 'The username',
            'notes' => 'Some notes here',
            'encrypted' => $this->encryptedPayloadForUsers('The super secret password', $this->user),
        ]);

        $this->post("/groups/{$this->user->primarygroup}/add", [
            'name' => 'Site2',
            'user' => 'The username',
            'notes' => 'No notes here',
            'encrypted' => $this->encryptedPayloadForUsers('The super secret password', $this->user),
        ]);

        $this->get('/search/Site2')
            ->assertOk()
            ->assertSee('Site2')
            ->assertDontSee('Site1');
        $this->get('/search/site')
            ->assertOk()
            ->assertSee('Site2')
            ->assertSee('Site1');
    }

    public function testSearchResultsIncludeWritePermissionsForOwnCredentials(): void
    {
        $this->post("/groups/{$this->user->primarygroup}/add", [
            'name' => 'Private site',
            'user' => 'The username',
            'notes' => '',
            'encrypted' => $this->encryptedPayloadForUsers('secret', $this->user),
        ]);

        $this->get('/search/Private')
            ->assertOk()
            ->assertViewHas('data', function ($credentials): bool {
                return $credentials->count() === 1
                    && $credentials->first()->can_update === true
                    && $credentials->first()->can_administer === false;
            });
    }

    /**
     * @return array<string, array{0: string, 1: bool, 2: bool}>
     */
    public static function sharedGroupPermissionProvider(): array
    {
        return [
            'read' => ['read', false, false],
            'write' => ['write', true, false],
            'admin' => ['admin', true, true],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('sharedGroupPermissionProvider')]
    public function testSearchResultsReflectSharedGroupPermission(string $permission, bool $expectedCanUpdate, bool $expectedCanAdminister): void
    {
        $group = new Group();
        $group->name = 'Shared';
        $group->save();
        $this->user->groups()->attach($group, ['permission' => 'admin']);

        $this->post("/groups/{$group->id}/add", [
            'name' => 'Shared site',
            'user' => 'The username',
            'notes' => '',
            'encrypted' => $this->encryptedPayloadForUsers('secret', $this->user),
        ]);

        $this->user->groups()->updateExistingPivot($group->id, ['permission' => $permission]);
        $this->user->unsetRelation('groups');

        $this->get('/search/Shared')
            ->assertOk()
            ->assertViewHas('data', function ($credentials) use ($expectedCanUpdate, $expectedCanAdminister): bool {
                return $credentials->count() === 1
                    && $credentials->first()->can_update === $expectedCanUpdate
                    && $credentials->first()->can_administer === $expectedCanAdminister;
            });
    }
}
