<?php

declare(strict_types=1);

namespace ThreadMesh\Dashboard\Router;

use Nette\Application\Routers\Route;
use Nette\Application\Routers\RouteList;

final class RouterFactory
{
    public static function createRouter(): RouteList
    {
        $router = new RouteList();
        $router->addRoute('dashboard/email/<id [a-f0-9]+>/trash', 'Dashboard:trash');
        $router->addRoute('dashboard/email/<id [a-f0-9]+>/content', 'Dashboard:content');
        $router->addRoute('dashboard/email/<id [a-f0-9]+>', 'Conversation:default');
        $router->addRoute('dashboard/folder', 'Mailbox:folder');
        $router->addRoute('dashboard/trash-selection', 'Mailbox:trash');
        $router->addRoute('dashboard/drafts', 'Compose:listing');
        $router->addRoute('dashboard/compose/save', 'Compose:save');
        $router->addRoute('dashboard/draft/<id [a-f0-9]+>/delivery', 'Compose:delivery');
        $router->addRoute('dashboard/draft/<id [a-f0-9]+>/submit', 'Compose:submit');
        $router->addRoute('dashboard/draft/<id [a-f0-9]+>', 'Compose:default');
        $router->addRoute('dashboard/compose', 'Compose:default');
        $router->addRoute('dashboard[/]', 'Mailbox:default');
        $router->addRoute('dashboard/legacy', 'Dashboard:default');

        return $router;
    }
}
