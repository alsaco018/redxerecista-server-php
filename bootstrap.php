<?php

declare(strict_types=1);

$root = __DIR__;

spl_autoload_register(static function (string $class) use ($root): void {
  $prefix = 'RedXerecista\\Sports\\';
  if (!str_starts_with($class, $prefix)) {
    return;
  }
  $relative = substr($class, strlen($prefix));
  $file = $root . '/src/' . str_replace('\\', '/', $relative) . '.php';
  if (is_file($file)) {
    require_once $file;
  }
});

\RedXerecista\Sports\Config::boot($root);
