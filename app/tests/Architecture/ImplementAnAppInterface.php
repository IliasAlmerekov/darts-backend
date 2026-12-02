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

/**
 * Requires the class to implement an interface of the application (`App\...`), which its
 * callers and the unit test mocks depend on. A framework interface such as Doctrine's
 * ObjectRepository does not count.
 */
final class ImplementAnAppInterface implements Expression
{
    public function describe(ClassDescription $theClass, string $because): Description
    {
        return new Description("{$theClass->getName()} should implement an App\\ interface", $because);
    }

    public function evaluate(ClassDescription $theClass, Violations $violations, string $because): void
    {
        $fqcn = $theClass->getFQCN();
        if (!class_exists($fqcn) || self::isMetBy($fqcn)) {
            return;
        }

        $violations->add(Violation::create(
            $fqcn,
            ViolationMessage::selfExplanatory($this->describe($theClass, $because)),
            $theClass->getFilePath()
        ));
    }

    /**
     * Tells whether the class implements an interface of the application.
     *
     * @param class-string $fqcn
     */
    public static function isMetBy(string $fqcn): bool
    {
        foreach (new ReflectionClass($fqcn)->getInterfaceNames() as $interface) {
            if (str_starts_with($interface, 'App\\')) {
                return true;
            }
        }

        return false;
    }
}
