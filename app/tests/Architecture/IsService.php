<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use Arkitect\Analyzer\ClassDescription;
use Arkitect\Expression\Description;
use Arkitect\Expression\Expression;
use Arkitect\Rules\Violation;
use Arkitect\Rules\ViolationMessage;
use Arkitect\Rules\Violations;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * Matches a service: a class whose constructor takes an injected interface, or a class that
 * is not readonly and declares a non-static method other than its constructor. A stateless
 * rule class with only static methods and no injected dependencies, such as NewestGameRule,
 * does not match; that is the exception docs/architecture.md makes. Nor does a readonly
 * value object whose constructor takes only plain values and entities, such as OpenLobby.
 */
final class IsService implements Expression
{
    public function describe(ClassDescription $theClass, string $because): Description
    {
        return new Description("{$theClass->getName()} should be a service", $because);
    }

    public function evaluate(ClassDescription $theClass, Violations $violations, string $because): void
    {
        $fqcn = $theClass->getFQCN();
        if (!class_exists($fqcn) || $this->isService(new ReflectionClass($fqcn))) {
            return;
        }

        $violations->add(Violation::create(
            $fqcn,
            ViolationMessage::selfExplanatory($this->describe($theClass, $because)),
            $theClass->getFilePath()
        ));
    }

    /**
     * @param ReflectionClass<object> $class
     */
    private function isService(ReflectionClass $class): bool
    {
        foreach ($class->getConstructor()?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof ReflectionNamedType && interface_exists($type->getName())) {
                return true;
            }
        }

        if ($class->isReadOnly()) {
            return false;
        }

        return array_any($class->getMethods(), fn (ReflectionMethod $method): bool => $method->class === $class->getName() && !$method->isStatic() && !$method->isConstructor());
    }
}
