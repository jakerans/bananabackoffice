<?php

namespace Tests\Support;

use Livewire\Attributes\Computed;
use Livewire\Component;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\PropertiesClassReflectionExtension;
use PHPStan\Reflection\PropertyReflection;

/** Teach PHPStan the read-only property contract of Livewire's computed getters. */
final class LivewireComputedProperties implements PropertiesClassReflectionExtension
{
    public function hasProperty(ClassReflection $classReflection, string $propertyName): bool
    {
        if (! $classReflection->isSubclassOf(Component::class) || ! $classReflection->hasNativeMethod($propertyName)) {
            return false;
        }

        $method = $classReflection->getNativeMethod($propertyName);
        if (! $method->isPublic() || $method->isStatic() || $method->getName() !== $propertyName || $method->getVariants()[0]->getParameters() !== []) {
            return false;
        }

        foreach ($method->getAttributes() as $attribute) {
            if ($attribute->getName() === Computed::class) {
                return true;
            }
        }

        return false;
    }

    public function getProperty(ClassReflection $classReflection, string $propertyName): PropertyReflection
    {
        return new LivewireComputedProperty($classReflection->getNativeMethod($propertyName));
    }
}
