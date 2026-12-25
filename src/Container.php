<?php

declare(strict_types=1);

namespace G\Container;

use Psr\Container\{ContainerInterface, NotFoundExceptionInterface};
use G\Container\Exception\{ContainerException, NotFoundException};
use G\Container\Resolver\{Resolver, ResolverInterface};
use ReflectionClass;

/**
 * PSR-11 container.
 *
 * An entry is either a plain value, returned as is, or something the resolver can build
 * (a factory or a class name), built on first access and then shared, unless the entry
 * was flagged with isFactory(). An entry defined by the name of another class is that class:
 * same definition, same shared instance.
 *
 * A class which was never defined is built on first access when it is instantiable
 * (autowiring) and then shared. The container itself is available under
 * Psr\Container\ContainerInterface and its own class names, unless they were defined.
 */
class Container implements ContainerInterface
{
    /** @var array<string,mixed> */
    protected array $entries = [];

    /** The last id that was set */
    protected string $lastId = '';

    /** @var array<string,bool> */
    protected array $factories = [];

    /** @var array<string,mixed> */
    protected array $resolved = [];

    /** @var array<string,true> Entries whose target is being read, to detect circular references */
    private array $following = [];

    protected ResolverInterface $resolver;

    public function __construct(?ResolverInterface $resolver = null)
    {
        $this->resolver = $resolver ?? new Resolver($this);
    }

    public function get(string $id)
    {
        if (array_key_exists($id, $this->resolved)) {
            return $this->resolved[$id];
        }

        $id = $this->normalize($id);
        $defined = array_key_exists($id, $this->entries);

        if (array_key_exists($id, $this->resolved)) {
            return $this->resolved[$id];
        }

        if (!$defined && $this->isSelf($id)) {
            return $this;
        }

        if (!$defined && !$this->isAutowirable($id)) {
            throw new NotFoundException(
                "No entry found for '$id'" . ($this->isType($id)
                    ? ": it cannot be instantiated, define the implementation to use with set('$id', ...)"
                    : '')
            );
        }

        try {
            $target = $defined ? $this->targetOf($id) : null;
            if ($target !== null) {
                return $this->follow($id, $target);
            }

            $value = $this->build($id);
        } catch (NotFoundExceptionInterface $e) {
            // PSR-11: has() told that this entry exists, something it needs does not
            throw new ContainerException("Unable to build the entry '$id': " . $e->getMessage(), 0, $e);
        }

        if (!isset($this->factories[$id])) {
            $this->resolved[$id] = $value;
        }

        return $value;
    }

    public function has(string $id): bool
    {
        return $this->isDefined($id) || $this->isAutowirable($this->normalize($id));
    }

    /**
     * Tell whether an identifier was defined with set() or designates the container itself,
     * as opposed to a class that would only be autowired.
     *
     * @param string $id The identifier of the entry.
     *
     * @return bool
     */
    public function isDefined(string $id): bool
    {
        return array_key_exists($id, $this->entries)
            || array_key_exists($id = $this->normalize($id), $this->entries)
            || $this->isSelf($id);
    }

    /**
     * Tell whether the shared instance of an entry has already been built by get().
     *
     * Always false for a factory entry (never shared) and for the container itself. An
     * entry defined by the name of another one shares the instance of the latter.
     * Useful to act on a service only when it was used, without building it.
     *
     * @param string $id The identifier of the entry.
     *
     * @return bool
     */
    public function isResolved(string $id): bool
    {
        $seen = [];
        do {
            $id = $this->normalize($id);
            if (array_key_exists($id, $this->resolved)) {
                return true;
            }
            $seen[$id] = true;
            if (isset($this->factories[$id])) {
                return false;
            }
            try {
                $id = array_key_exists($id, $this->entries) ? $this->targetOf($id) : null;
            } catch (ContainerException) {
                return false; // get() reports it
            }
        } while ($id !== null && !isset($seen[$id]));

        return false;
    }

    /**
     * Define an entry, replacing any previous definition of the same identifier. The services
     * already built keep the instances they received.
     *
     * @param string $id The identifier of the entry.
     * @param mixed $value The value of the entry; null removes the entry.
     *
     * @return self
     */
    public function set(string $id, $value): self
    {
        $id = ltrim($id, '\\');

        // Forget everything known about a previous definition (shared instance, factory flag)
        unset($this->entries[$id], $this->factories[$id], $this->resolved[$id]);

        if ($value === null) {
            if ($this->lastId === $id) {
                $this->lastId = '';
            }

            return $this;
        }

        $this->lastId = $id;
        $this->entries[$id] = $value;
        return $this;
    }

    /**
     * Flag an entry as a factory: it is built again on every get() instead of being shared.
     *
     * @param string $id The identifier of the entry.
     *
     * If empty, the last identifier set will be used.
     *
     * @return self
     */
    public function isFactory(string $id = ''): self
    {
        $id = $id !== '' ? $this->normalize($id) : $this->lastId;
        if ($id !== '') {
            $this->factories[$id] = true;
            unset($this->resolved[$id]);
        }
        return $this;
    }

    /**
     * PHP ignores the leading backslash and the case of a class name: both spellings must
     * reach the same entry.
     */
    private function normalize(string $id): string
    {
        $id = ltrim($id, '\\');

        return !array_key_exists($id, $this->entries) && $this->isType($id)
            ? (new ReflectionClass($id))->getName()
            : $id;
    }

    /**
     * @phpstan-assert-if-true class-string $id
     */
    private function isType(string $id): bool
    {
        return class_exists($id) || interface_exists($id) || trait_exists($id);
    }

    /**
     * Same as isType(), for the exact name (or an alias) only: 'locale' is not the class Locale.
     */
    private function isTypeName(string $id): bool
    {
        if (!$this->isType($id)) {
            return false;
        }

        $name = (new ReflectionClass($id))->getName();

        return $name === $id || strcasecmp($name, $id) !== 0;
    }

    /**
     * The entry another one refers to by its name: set(LoggerInterface::class, FileLogger::class).
     *
     * @throws ContainerException If a class or an interface is defined by a string which is not an entry.
     */
    private function targetOf(string $id): ?string
    {
        $value = $this->entries[$id];
        if (!is_string($value) || $this->normalize($value) === $id) {
            return null;
        }

        if ($this->isTypeName($id)) {
            if ($this->has($value) || $this->isType($value)) {
                return $value;
            }
            if (!$this->resolver->isResolvable($value)) {
                throw new ContainerException("The entry '$id' refers to '$value', neither a class nor an entry");
            }

            return null;
        }
        return class_exists($value) && $this->resolver->isResolvable($value) ? $value : null;
    }

    /**
     * Value of the entry $target for the entry $id: the shared instance of $target, or a new
     * one when $id is flagged as a factory or $new is true.
     *
     * @throws ContainerException
     */
    private function follow(string $id, string $target, bool $new = false): mixed
    {
        if (isset($this->following[$id])) {
            throw new ContainerException("Circular dependency detected while resolving '$id'");
        }

        $this->following[$id] = true;
        try {
            if (!$new && !isset($this->factories[$id])) {
                return $this->get($target);
            }

            $target = $this->normalize($target);
            if (!array_key_exists($target, $this->entries)) {
                return $this->isSelf($target) || !$this->isAutowirable($target)
                    ? $this->get($target)
                    : $this->build($target);
            }

            $next = $this->targetOf($target);

            return $next !== null ? $this->follow($target, $next, true) : $this->build($target);
        } finally {
            unset($this->following[$id]);
        }
    }

    private function build(string $id): mixed
    {
        $value = array_key_exists($id, $this->entries) ? $this->entries[$id] : $id;
        if (is_string($value) && $this->isTypeName($id) && $this->normalize($value) === $id) {
            $value = $id; // the class itself, whatever the spelling
        }
        return $this->resolver->isResolvable($value) ? $this->resolver->resolve($value) : $value;
    }

    /**
     * Tell whether an identifier designates the container itself.
     */
    protected function isSelf(string $id): bool
    {
        return $id === ContainerInterface::class || $id === self::class || $id === static::class;
    }

    /**
     * Tell whether an undefined identifier is the name of an instantiable class.
     */
    protected function isAutowirable(string $id): bool
    {
        return class_exists($id) && (new ReflectionClass($id))->isInstantiable();
    }
}
