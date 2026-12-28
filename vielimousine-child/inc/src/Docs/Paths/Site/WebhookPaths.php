<?php
declare(strict_types=1);

namespace Vie\Docs\Paths\Site;

use Vie\Docs\Operation;
use Vie\Docs\PathGroup;
use Vie\Docs\Schema;

final class WebhookPaths implements PathGroup
{
    public static function tag(): array
    {
        return ['webhooks', 'Webhook', 'Điểm nhận thông báo từ cổng thanh toán. Xác thực bằng chữ ký, không dùng khóa API hay access token.'];
    }

    public static function operations(): array
    {
        $result = Schema::infer(['success' => true]);
        $failed = ['success' => false];
        return [
            Operation::post('/payments/sepay/webhook', 'receiveSepayWebhook', 'Nhận giao dịch từ SePay', 'SePay gọi khi tài khoản nhận tiền. Chữ ký là sha256= cộng HMAC-SHA256 của chuỗi "<timestamp>.<nội dung gốc>" với khóa ký webhook; timestamp lệch tối đa 300 giây. Gửi lặp cùng id không ghi nhận hai lần. Phản hồi không có khung chung; SePay sẽ gửi lại khi nhận mã khác 200.')
                ->signature()
                ->header('X-SePay-Signature', 'required|string', 'Chữ ký dạng sha256=<64 ký tự hex>.', 'sha256=' . str_repeat('0', 64))
                ->header('X-SePay-Timestamp', 'required|string', 'Thời điểm ký, Unix timestamp tính bằng giây.', '1803868200')
                ->body([
                    'id'             => 'required|int',
                    'code'           => 'nullable|string',
                    'content'        => 'nullable|string',
                    'description'    => 'nullable|string',
                    'transferType'   => 'required|string|in:in,out',
                    'transferAmount' => 'required|int|min:1',
                ], ['id' => 90001, 'code' => 'VIE270301A1B2', 'content' => 'VIE270301A1B2 thanh toan', 'transferType' => 'in', 'transferAmount' => 1000000])
                ->danger('Có thể ghi nhận tiền vào đơn hàng hoặc báo giá thật.')
                ->raw('Đã tiếp nhận', $result, ['success' => true])
                ->failsRaw(400, 'Nội dung không phải JSON hoặc thiếu id', $failed)
                ->failsRaw(401, 'Chữ ký hoặc timestamp không hợp lệ', $failed)
                ->failsRaw(500, 'Lỗi tạm thời, SePay sẽ gửi lại', $failed),
        ];
    }
}
