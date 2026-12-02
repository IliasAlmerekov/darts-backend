<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use Arkitect\Analyzer\ClassDescription;
use Arkitect\Expression\Description;
use Arkitect\Expression\Expression;
use Arkitect\Rules\Violation;
use Arkitect\Rules\ViolationMessage;
use Arkitect\Rules\Violations;

/**
 * Forbids a dependency on a service or repository class that has an interface: the caller
 * uses the interface. Rule classes and value objects without an interface stay allowed.
 */
final class NotDependOnImplementations implements Expression
{
    private const NAMESPACES = ['App\\Service\\', 'App\\Repository\\'];

    public function describe(ClassDescription $theClass, string $because): Description
    {
        return new Description(
            'should depend on the interface of a service or repository, not on its class',
            $because
        );
    }

    public function evaluate(ClassDescription $theClass, Violations $violations, string $because): void
    {
        foreach ($theClass->getDependencies() as $dependency) {
            $target = $dependency->getFQCN()->toString();
            if ($target === $theClass->getFQCN() || !self::isImplementation($target)) {
                continue;
            }

            $violations->add(Violation::createWithErrorLine(
                $theClass->getFQCN(),
                ViolationMessage::withDescription($this->describe($theClass, $because), "depends on {$target}"),
                $dependency->getLine(),
                $theClass->getFilePath()
            ));
        }
    }

    private static function isImplementation(string $fqcn): bool
    {
        $inScope = false;
        foreach (self::NAMESPACES as $namespace) {
            $inScope = $inScope || str_starts_with($fqcn, $namespace);
        }

        return $inScope && class_exists($fqcn) && ImplementAnAppInterface::isMetBy($fqcn);
    }
}
