<?php

use App\Models\User;

test('a guest at the home page is sent to sign in', function () {
    $this->get('/')->assertRedirect('/login');
});

test('a signed-in person sees who they are and can sign out', function () {
    $user = User::factory()->create(['name' => 'Ada Admin']);

    $this->actingAs($user)
        ->followingRedirects()
        ->get('/')
        ->assertOk()
        ->assertSee('Ada Admin')
        ->assertSee('action="'.route('logout').'"', escape: false)
        ->assertSee('Sign out');
});
