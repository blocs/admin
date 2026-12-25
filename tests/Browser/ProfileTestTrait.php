<?php

namespace Tests\Browser;

use App\Models\User;
use Laravel\Dusk\Browser;

trait ProfileTestTrait
{
    use ModalTestTrait;

    private function updateAvatar(Browser $browser, string $email): void
    {
        $userId = User::query()->where('email', $email)->value('id');

        $browser->visit("/admin/profile/{$userId}/edit")
            ->scrollIntoView('footer')
            ->attach('input.dz-hidden-input', __DIR__.'/upload/logo.png')
            // アップロードが終わる前に更新すると、ファイルが保存されない
            ->waitFor('.dz-preview[data-ai-filename]')
            ->click('button[data-bs-target="#modalUpdate"]');

        $this->confirmModal($browser, '#modalUpdate');
    }
}
