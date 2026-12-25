<?php

namespace Tests\Browser;

use Laravel\Dusk\Browser;

trait UserTestTrait
{
    use ModalTestTrait;

    private function createUser(Browser $browser, string $email, string $password): void
    {
        $browser->visit('/admin/user/create')
            ->type('email', $email)
            ->type('password', $password)
            ->type('repassword', $password)
            ->type('name', fake()->name())
            ->click('input.form-check-input[name="role[]"][value="admin"]')
            ->click('button[data-bs-target="#modalStore"]');

        $this->confirmModal($browser, '#modalStore');
    }

    private function searchUser(Browser $browser, string $email): void
    {
        $browser->visit('/admin/user');

        // 検索条件が空のときは検索欄が閉じているので、開いてから入力する
        if ($browser->element('a.summary-search') !== null) {
            $browser->click('a.summary-search');
        }

        $browser->type('input[name="search"]', $email)
            ->clickAndWaitForReload('button.btn.btn-outline-secondary.m-0');
    }

    private function updateUser(Browser $browser, string $email, string $name): void
    {
        $this->searchUser($browser, $email);

        $browser->clickAndWaitForReload('table.dataTable-table tbody tr:first-child a[href$="/edit"]')
            ->type('name', $name)
            ->click('button[data-bs-target="#modalUpdate"]');

        $this->confirmModal($browser, '#modalUpdate');
        $this->clearFilters($browser);
    }

    private function destroyUser(Browser $browser, string $email): void
    {
        $this->searchUser($browser, $email);

        $browser->clickAndWaitForReload('table.dataTable-table tbody tr:first-child td.text-nowrap a:nth-of-type(3)')
            ->click('button[data-bs-target="#modalDestroy"]');

        $this->confirmModal($browser, '#modalDestroy', 'button.btn.btn-danger');
        $this->clearFilters($browser);
    }

    private function deleteUser(Browser $browser, string $email): void
    {
        $this->searchUser($browser, $email);

        $browser->click('input[name="users[0][selectedRows][]"]')
            ->click('button[data-bs-target="#modalDestroy"]');

        $this->confirmModal($browser, '#modalDestroy', 'button.btn.btn-danger');
        $this->clearFilters($browser);
    }

    private function invalidUser(Browser $browser, string $email): void
    {
        $this->searchUser($browser, $email);

        $browser->click('table.dataTable-table tbody tr:first-child a[data-bs-target="#modalInactivate"]');

        $this->confirmModal($browser, '#modalInactivate', 'button.btn.btn-warning');
        $this->clearFilters($browser);
    }

    private function validUser(Browser $browser, string $email): void
    {
        $this->searchUser($browser, $email);

        $browser->click('table.dataTable-table tbody tr:first-child a[data-bs-target="#modalActivate"]');

        $this->confirmModal($browser, '#modalActivate', 'button.btn-success');
        $this->clearFilters($browser);
    }

    private function clearFilters(Browser $browser): void
    {
        $browser->clickAndWaitForReload('button.clear');
    }
}
