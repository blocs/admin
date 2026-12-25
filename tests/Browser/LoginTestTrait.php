<?php

namespace Tests\Browser;

use Laravel\Dusk\Browser;

trait LoginTestTrait
{
    private function login(Browser $browser, string $email, string $password): void
    {
        $browser->visit('/login')
            ->type('email', $email)
            ->type('password', $password)
            ->clickAndWaitForReload('button[type="submit"]');
    }

    private function logout(Browser $browser): void
    {
        $browser->driver->manage()->deleteAllCookies();
        $browser->visit('/login');
    }
}
