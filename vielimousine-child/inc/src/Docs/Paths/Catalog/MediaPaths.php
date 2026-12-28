<?php
declare(strict_types=1);

namespace Vie\Docs\Paths\Catalog;

use Vie\Docs\Entities\EntityCatalog;
use Vie\Docs\Operation;
use Vie\Docs\PathGroup;
use Vie\Docs\Schema;
use Vie\Validation\Schemas\MediaValidation;

final class MediaPaths implements PathGroup
{
    private const CAP = 'vie_manage_media';

    public static function tag(): array
    {
        return ['media', 'Thư viện ảnh', 'Tải lên, tra cứu và quản lý ảnh dùng cho khách sạn, loại phòng.'];
    }

    public static function operations(): array
    {
        $item = static fn(Operation $op): Operation => $op->cap(self::CAP)->pathParam('id', 'ID ảnh.', 510)->fails(404, 'not_found', 'Media không tồn tại');
        return [
            Operation::get('/media', 'listMedia', 'Danh sách ảnh', 'Lấy ảnh trong thư viện, mới nhất trước.')
                ->cap(self::CAP)
                ->query('page', 'int|min:1', 'Trang cần lấy, bắt đầu từ 1.', 1, 1)
                ->query('per_page', 'int|min:1|max:60', 'Số ảnh mỗi trang.', 24, 24)
                ->query('q', 'string', 'Từ khóa tìm kiếm.')
                ->page('Media'),

            Operation::post('/media', 'uploadMedia', 'Tải ảnh lên', 'Gửi dạng multipart/form-data với trường file. Nhận JPG, PNG, WebP, GIF; tối đa 10 MB. Định dạng được kiểm tra theo nội dung tệp.')
                ->cap(self::CAP)
                ->upload('file', 'Tệp ảnh JPG, PNG, WebP hoặc GIF, tối đa 10 MB.')
                ->entity('Media', 201)
                ->fails(422, 'no_file', 'Thiếu file upload (field key: file).', 'file')
                ->fails(422, 'upload_failed', 'Không thể tải tệp lên, vui lòng thử lại.'),

            $item(Operation::get('/media/{id}', 'getMedia', 'Chi tiết ảnh', 'Lấy một ảnh kèm danh sách nơi đang dùng.'))->entity('MediaDetail'),

            $item(Operation::update('/media/{id}', 'updateMedia', 'Sửa thông tin ảnh', 'Cập nhật tiêu đề, văn bản thay thế và chú thích. Không thay tệp ảnh.'))
                ->body(MediaValidation::updateRules(), ['title' => 'Phòng Deluxe', 'alt' => 'Giường đôi nhìn ra biển'])
                ->data(EntityCatalog::example('Media'), 200, Schema::ref('Media'))
                ->fails(422, 'validation_error', 'title không được vượt quá 255 ký tự', 'title'),

            $item(Operation::delete('/media/{id}', 'deleteMedia', 'Xóa ảnh', 'Xóa ảnh khỏi thư viện. Bị từ chối khi ảnh đang được dùng.'))
                ->danger('Xóa hẳn tệp ảnh trên máy chủ, không thể hoàn tác.')
                ->fails(409, 'in_use', 'Ảnh đang được dùng ở: hotel #12 (Khách sạn Biển Xanh)')
                ->fails(500, 'delete_failed', 'Không thể xóa tệp media, vui lòng thử lại.'),
        ];
    }
}
