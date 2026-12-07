<?php

namespace SocialPoster\Concerns;

use ReflectionClass;
use ReflectionProperty;

/**
 * SerializesModels::__unserialize(), with each property set through the
 * class that declares it. Before PHP 8.4 only that class may initialize its
 * readonly properties, and Laravel reflects them on the payload's class: a
 * subclass of a job (AddThreadReplyJob, PublishThreadReplyJob) then fails
 * to unserialize ("Cannot initialize readonly property ... from scope ...").
 *
 * For a class that uses SerializesModels.
 */
trait RestoresJobProperties
{
    /** @param  array<string, mixed>  $values */
    protected function restoreProperties(array $values): void
    {
        foreach ((new ReflectionClass($this))->getProperties() as $property) {
            if ($property->isStatic()) {
                continue;
            }

            $declaring = $property->getDeclaringClass()->getName();
            $name = $property->getName();

            $key = match (true) {
                $property->isPrivate() => "\0{$declaring}\0{$name}",
                $property->isProtected() => "\0*\0{$name}",
                default => $name,
            };

            if (! array_key_exists($key, $values)) {
                continue;
            }

            (new ReflectionProperty($declaring, $name))->setValue($this, $this->getRestoredPropertyValue($values[$key]));
        }
    }
}
