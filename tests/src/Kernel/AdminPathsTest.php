<?php

declare(strict_types=1);

namespace Drupal\Tests\lark\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests where Lark's administration pages live.
 */
#[Group('lark')]
#[RunTestsInSeparateProcesses]
class AdminPathsTest extends KernelTestBase {

  /**
   * The path every Lark administration page is under.
   */
  private const string ADMIN_PREFIX = '/admin/config/lark';

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['lark', 'lark_transaction', 'user', 'system'];

  /**
   * Lark's administration pages are all under one path.
   */
  public function testAdminRoutesShareOnePrefix(): void {
    $checked = [];
    foreach ($this->container->get('router.route_provider')->getAllRoutes() as $name => $route) {
      if (!str_starts_with($name, 'lark.') && !str_starts_with($name, 'entity.lark_source.')) {
        continue;
      }
      $path = $route->getPath();
      // Tabs on other pages keep those pages' paths.
      if (!str_starts_with($path, '/admin/') || str_starts_with($path, '/admin/structure/menu/')) {
        continue;
      }
      $this->assertTrue(
        $path === self::ADMIN_PREFIX || str_starts_with($path, self::ADMIN_PREFIX . '/'),
        "$name is at $path",
      );
      $checked[] = $name;
    }

    $this->assertContains('lark.base', $checked);
    $this->assertContains('lark.settings', $checked);
    $this->assertContains('entity.lark_source.collection', $checked);
    $this->assertContains('lark.action_import_source', $checked);
    $this->assertContains('lark.transactions_plugins_list', $checked);
    $this->assertContains('lark.transactions_plugin_execute', $checked);
  }

  /**
   * Lark's menu links are under Configuration.
   */
  public function testMenuLinksAreUnderConfiguration(): void {
    /** @var \Drupal\Core\Menu\MenuLinkManagerInterface $links */
    $links = $this->container->get('plugin.manager.menu.link');
    $links->rebuild();

    $base = $links->getDefinition('lark.base');
    $this->assertSame('system.admin_config', $base['parent']);
    $this->assertSame('lark.base', $base['route_name']);

    $this->assertSame('lark.base', $links->getDefinition('entity.lark_source.collection')['parent']);
    $this->assertSame('lark.base', $links->getDefinition('lark.settings')['parent']);
  }

}
