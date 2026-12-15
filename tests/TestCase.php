<?php

namespace Tests;

use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    protected function teacher(?User $user = null): User
    {
        $user ??= User::factory()->create();
        $this->actingAs($user)->withSession(['teacher_version' => $user->session_version, 'teacher_last_activity' => now()->timestamp]);

        return $user;
    }
}
