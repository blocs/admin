<?php

namespace Tests\Browser;

use Laravel\Dusk\Browser;

trait ModalTestTrait
{
    /**
     * 確認モーダルのボタンを押し、送信後の画面に切り替わるまで待つ。
     */
    private function confirmModal(Browser $browser, string $selector, string $button = 'button.btn.btn-primary'): void
    {
        $browser->waitFor("{$selector} {$button}")
            ->clickAndWaitForReload("{$selector} {$button}");
    }
}
