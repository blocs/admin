<?php

namespace Blocs\Tests;

use Blocs\AdminServiceProvider;
use Blocs\Menu;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * 同じプロセスで複数のリクエストを処理しても、見出しとパンくずリストが
 * 次のリクエストへ持ち越されないことを確認する
 */
class MenuStateFlushTest extends TestCase
{
    protected function tearDown(): void
    {
        Menu::flush();
        Container::setInstance(null);

        parent::tearDown();
    }

    #[Test]
    public function breadcrumb_is_discarded_when_a_request_is_handled(): void
    {
        $app = $this->bootProvider();
        $this->leaveMenuState();

        $app['events']->dispatch(new RequestHandled(Request::create('/admin/user'), new Response));

        $this->assertSame([], $this->breadcrumbList());
    }

    #[Test]
    public function controller_is_rebuilt_after_a_request_is_handled(): void
    {
        $app = $this->bootProvider();
        $route = $this->routeHoldingController();
        $request = Request::create('/admin/profile/1/edit');
        $request->setRouteResolver(fn (): Route => $route);

        $app['events']->dispatch(new RequestHandled($request, new Response));

        $this->assertNull($route->controller);
    }

    #[Test]
    public function breadcrumb_is_discarded_when_octane_receives_a_request(): void
    {
        $app = $this->bootProvider();
        $this->leaveMenuState();

        $app['events']->dispatch('Laravel\Octane\Events\RequestReceived');

        $this->assertSame([], $this->breadcrumbList());
    }

    private function bootProvider(): Application
    {
        $app = new Application(sys_get_temp_dir());
        (new AdminServiceProvider($app))->boot();

        return $app;
    }

    /**
     * コンストラクタを実行済みのコントローラを保持しているルートを再現する。
     */
    private function routeHoldingController(): Route
    {
        $route = new Route('GET', '/admin/profile/{id}/edit', ['uses' => 'ProfileController@edit']);
        $route->controller = new \stdClass;

        return $route;
    }

    /**
     * 前のリクエストが残したパンくずリストを再現する。
     */
    private function leaveMenuState(): void
    {
        (new \ReflectionProperty(Menu::class, 'breadcrumbList'))->setValue(null, [['label' => 'ホーム']]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function breadcrumbList(): array
    {
        return (new \ReflectionProperty(Menu::class, 'breadcrumbList'))->getValue();
    }
}
