<?php

declare(strict_types=1);

namespace WaffleTests\Commons\HttpClient\Double;

use Psr\Http\Message\UriInterface;

/**
 * A PSR-7 URI that stores every part exactly as given, the way another library's URI may: no parsing, no
 * encoding, no validation. It stands for any `UriInterface` the client receives.
 */
final readonly class RawUri implements UriInterface
{
    public function __construct(
        private string $scheme = 'http',
        private string $host = '',
        private ?int $port = null,
        private string $path = '/',
        private string $query = '',
        private string $userInfo = '',
        private string $fragment = '',
    ) {}

    #[\Override]
    public function getScheme(): string
    {
        return $this->scheme;
    }

    #[\Override]
    public function getAuthority(): string
    {
        $authority = $this->userInfo !== '' ? $this->userInfo . '@' . $this->host : $this->host;

        return $this->port !== null ? $authority . ':' . $this->port : $authority;
    }

    #[\Override]
    public function getUserInfo(): string
    {
        return $this->userInfo;
    }

    #[\Override]
    public function getHost(): string
    {
        return $this->host;
    }

    #[\Override]
    public function getPort(): ?int
    {
        return $this->port;
    }

    #[\Override]
    public function getPath(): string
    {
        return $this->path;
    }

    #[\Override]
    public function getQuery(): string
    {
        return $this->query;
    }

    #[\Override]
    public function getFragment(): string
    {
        return $this->fragment;
    }

    #[\Override]
    public function withScheme(string $scheme): UriInterface
    {
        return clone($this, ['scheme' => $scheme]);
    }

    #[\Override]
    public function withUserInfo(string $user, #[\SensitiveParameter] ?string $password = null): UriInterface
    {
        return clone($this, ['userInfo' => $password !== null ? $user . ':' . $password : $user]);
    }

    #[\Override]
    public function withHost(string $host): UriInterface
    {
        return clone($this, ['host' => $host]);
    }

    #[\Override]
    public function withPort(?int $port): UriInterface
    {
        return clone($this, ['port' => $port]);
    }

    #[\Override]
    public function withPath(string $path): UriInterface
    {
        return clone($this, ['path' => $path]);
    }

    #[\Override]
    public function withQuery(string $query): UriInterface
    {
        return clone($this, ['query' => $query]);
    }

    #[\Override]
    public function withFragment(string $fragment): UriInterface
    {
        return clone($this, ['fragment' => $fragment]);
    }

    #[\Override]
    public function __toString(): string
    {
        $uri = $this->scheme !== '' ? $this->scheme . '://' . $this->getAuthority() : '//' . $this->getAuthority();
        $uri .= $this->path;
        if ($this->query !== '') {
            $uri .= '?' . $this->query;
        }

        return $this->fragment !== '' ? $uri . '#' . $this->fragment : $uri;
    }
}
