<?php

it('serves the public privacy policy, terms, and account deletion pages', function (): void {
    $this->get('/privacy-policy')
        ->assertOk()
        ->assertSee('Privacy Policy')
        ->assertSee('Delete Account');

    $this->get('/terms-of-service')
        ->assertOk()
        ->assertSee('Terms of Service');

    $this->get('/account-deletion')
        ->assertOk()
        ->assertSee('Delete Your Account')
        ->assertSee('Delete Account');
});
