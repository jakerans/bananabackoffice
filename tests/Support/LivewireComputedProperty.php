<?php

namespace Tests\Support;

use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\PropertyReflection;
use PHPStan\TrinaryLogic;
use PHPStan\Type\NeverType;
use PHPStan\Type\Type;

final readonly class LivewireComputedProperty implements PropertyReflection
{
    public function __construct(private ExtendedMethodReflection $getter) {}

    public function getDeclaringClass(): ClassReflection
    {
        return $this->getter->getDeclaringClass();
    }

    public function getReadableType(): Type
    {
        return $this->getter->getVariants()[0]->getReturnType();
    }

    public function getWritableType(): Type
    {
        return new NeverType;
    }

    public function isStatic(): bool
    {
        return false;
    }

    public function isPrivate(): bool
    {
        return false;
    }

    public function isPublic(): bool
    {
        return true;
    }

    public function isReadable(): bool
    {
        return true;
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function canChangeTypeAfterAssignment(): bool
    {
        return false;
    }

    public function getDocComment(): ?string
    {
        return $this->getter->getDocComment();
    }

    public function isDeprecated(): TrinaryLogic
    {
        return $this->getter->isDeprecated();
    }

    public function getDeprecatedDescription(): ?string
    {
        return $this->getter->getDeprecatedDescription();
    }

    public function isInternal(): TrinaryLogic
    {
        return $this->getter->isInternal();
    }
}
