<?php

namespace Config;

// Shaped like Symfony Config's tree builder: end() declares members PHPStan's union merges.
interface NodeParent
{
}

class Children implements NodeParent
{
    public function node(string $name): Node
    {
        return new Node();
    }
}

class Node implements NodeParent
{
    /** @throws \InvalidArgumentException */
    public function check(string $message): static
    {
        return $this;
    }

    public function end(): NodeParent|Children|self|null
    {
        return null;
    }
}
