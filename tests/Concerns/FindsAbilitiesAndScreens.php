<?php

namespace Tests\Concerns;

use ReflectionClass;
use ReflectionMethod;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * P-248: finds, in the code as it is now, everything a power has to own: every public method of
 * every policy, and every Filament class that answers `canAccess` itself. Found by looking at the
 * files, not by a list kept beside them, so a new one cannot be missed by forgetting to add it.
 * An ability or a screen belongs to the class that DECLARES it; a subclass that only inherits asks
 * the parent's home (the policies and screens pass `self::class`).
 */
trait FindsAbilitiesAndScreens
{
    /** @return list<string> `PolicyClass::method` */
    protected function discoveredAbilities(): array
    {
        $found = [];
        foreach ($this->phpFilesUnderApp() as $file) {
            if (! preg_match('#/Policies/[^/]+\.php$#', $file)) {
                continue;
            }
            $class = $this->classOf($file);
            foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->isConstructor() || $method->isStatic() || $method->getDeclaringClass()->getName() !== $class) {
                    continue;
                }
                $found[] = $class.'::'.$method->getName();
            }
        }
        sort($found);

        return $found;
    }

    /** @return list<string> */
    protected function discoveredPolicies(): array
    {
        $found = [];
        foreach ($this->phpFilesUnderApp() as $file) {
            if (preg_match('#/Policies/[^/]+\.php$#', $file)) {
                $found[] = $this->classOf($file);
            }
        }
        sort($found);

        return $found;
    }

    /** @return list<string> */
    protected function discoveredScreens(): array
    {
        $found = [];
        foreach ($this->phpFilesUnderApp() as $file) {
            if (! str_contains($file, '/Filament/')) {
                continue;
            }
            $class = $this->classOf($file);
            if (! class_exists($class)) {
                continue;
            }
            $reflection = new ReflectionClass($class);
            if ($reflection->isAbstract() || ! $reflection->hasMethod('canAccess')) {
                continue;
            }
            $own = $reflection->getMethod('canAccess');
            if ($own->getDeclaringClass()->getName() === $class && str_starts_with((string) $own->getFileName(), app_path())) {
                $found[] = $class;
            }
        }
        sort($found);

        return $found;
    }

    /** @return list<string> */
    private function phpFilesUnderApp(): array
    {
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = str_replace('\\', '/', $file->getPathname());
            }
        }
        sort($files);

        return $files;
    }

    private function classOf(string $file): string
    {
        $relative = substr($file, strlen(str_replace('\\', '/', app_path())) + 1, -4);

        return 'App\\'.str_replace('/', '\\', $relative);
    }
}
