<?php
declare(strict_types=1);

namespace Vie\Service\Auth\ApiKey;

/** Danh tính của request đã xác thực bằng khóa API: người tạo khóa, thu hẹp theo phạm vi của khóa. */
final readonly class ApiKeyPrincipal
{
    /** @param string[] $scopes */
    public function __construct(
        public int $keyId,
        public int $userId,
        public array $scopes,
    ) {
    }

    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }

    /**
     * Thu hẹp quyền thật của người tạo khóa về đúng phần mà phạm vi cho phép.
     *
     * @param array<string,bool> $allcaps
     * @return array<string,bool>
     */
    public function restrict(array $allcaps): array
    {
        $granted = array_flip([...ApiScopes::capabilities($this->scopes), 'read']);
        return array_intersect_key($allcaps, $granted);
    }
}
