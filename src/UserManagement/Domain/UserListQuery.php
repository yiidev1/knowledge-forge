<?php

declare(strict_types=1);

namespace App\UserManagement\Domain;

use function array_keys;
use function ctype_digit;
use function in_array;
use function is_string;
use function max;
use function mb_substr;
use function trim;

/**
 * The User Management filters, read from the query string. Anything unrecognised is ignored rather than
 * refused, so a hand-edited address still shows a page; nothing here ever reaches SQL except as a bound value.
 */
final readonly class UserListQuery
{
    public const TYPES = ['agent' => 'Agent', 'operation' => 'Operation', 'trainee' => 'Trainee'];
    /** Filter value => the value Order58 stores (`disable`, not `disabled`). */
    public const STATUSES = ['active' => 'active', 'inactive' => 'inactive', 'disabled' => 'disable'];
    public const PAGE_SIZES = [25, 50, 100];
    private const SEARCH_MAX = 100;

    public function __construct(
        public ?string $type = null,
        public ?string $status = null,
        public string $search = '',
        public int $perPage = 25,
        public int $page = 1,
    ) {}

    /** @param array<array-key, mixed> $params */
    public static function fromRequest(array $params): self
    {
        $type = self::pick($params, 'type', array_keys(self::TYPES));
        $status = self::pick($params, 'status', array_keys(self::STATUSES));
        $search = isset($params['q']) && is_string($params['q']) ? mb_substr(trim($params['q']), 0, self::SEARCH_MAX) : '';
        $perPage = isset($params['per_page']) && is_string($params['per_page']) && ctype_digit($params['per_page'])
            && in_array((int) $params['per_page'], self::PAGE_SIZES, true) ? (int) $params['per_page'] : 25;
        $page = isset($params['page']) && is_string($params['page']) && ctype_digit($params['page'])
            && (int) $params['page'] >= 1 && (int) $params['page'] <= 100000 ? (int) $params['page'] : 1;

        return new self($type, $status, $search, $perPage, $page);
    }

    public function withPage(int $page): self
    {
        return new self($this->type, $this->status, $this->search, $this->perPage, max(1, $page));
    }

    public function offset(): int
    {
        return ($this->page - 1) * $this->perPage;
    }

    /** The value stored in `order58_agents.status`, or null for all statuses. */
    public function storedStatus(): ?string
    {
        return $this->status === null ? null : self::STATUSES[$this->status];
    }

    /**
     * The filters as query parameters, defaults left out — for links, the pager and the return address.
     *
     * @return array<string, string>
     */
    public function toParams(bool $withPage = false): array
    {
        $params = [];

        if ($this->type !== null) {
            $params['type'] = $this->type;
        }
        if ($this->status !== null) {
            $params['status'] = $this->status;
        }
        if ($this->search !== '') {
            $params['q'] = $this->search;
        }
        if ($this->perPage !== 25) {
            $params['per_page'] = (string) $this->perPage;
        }
        if ($withPage && $this->page > 1) {
            $params['page'] = (string) $this->page;
        }

        return $params;
    }

    /**
     * @param array<array-key, mixed> $params
     * @param list<string>            $allowed
     */
    private static function pick(array $params, string $key, array $allowed): ?string
    {
        $value = $params[$key] ?? null;

        return is_string($value) && in_array($value, $allowed, true) ? $value : null;
    }
}
