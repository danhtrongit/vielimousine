<?php
declare(strict_types=1);

namespace Vie\Docs;

/** Một nhóm API trong tài liệu, tương ứng một tag. */
interface PathGroup
{
    /** @return array{string,string,string} [slug, tên hiển thị, mô tả] */
    public static function tag(): array;

    /** @return Operation[] */
    public static function operations(): array;
}
