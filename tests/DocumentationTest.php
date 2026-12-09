<?php

declare(strict_types=1);

namespace Freddy\Webmail\Tests;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * Toute classe de src/ et chacune de ses méthodes publiques porte un bloc PHPDoc.
 *
 * Le contrôle est volontairement simple (présence du bloc) : il empêche
 * d'ajouter une méthode publique sans en expliquer le rôle.
 *
 * @see https://docs.phpdoc.org/guide/getting-started/what-is-a-docblock.html DocBlock
 */
final class DocumentationTest extends TestCase
{
    /**
     * Classes, interfaces et exceptions déclarées dans src/ (PSR-4 : Freddy\Webmail\).
     *
     * @return list<class-string>
     */
    private static function classes(): array
    {
        $root = dirname(__DIR__) . '/src/';
        $classes = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));
        foreach ($files as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $relative = substr($file->getPathname(), strlen($root), -4);
                $classes[] = 'Freddy\\Webmail\\' . str_replace('/', '\\', $relative);
            }
        }
        sort($classes);
        return $classes;
    }

    public function testEveryClassAndPublicMethodIsDocumented(): void
    {
        $missing = [];
        foreach (self::classes() as $class) {
            $reflection = new ReflectionClass($class);
            if ($reflection->getDocComment() === false) {
                $missing[] = $class;
            }
            foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->getDeclaringClass()->getName() === $class && $method->getDocComment() === false) {
                    $missing[] = $class . '::' . $method->getName() . '()';
                }
            }
        }
        $this->assertSame([], $missing, 'PHPDoc manquant');
    }
}
