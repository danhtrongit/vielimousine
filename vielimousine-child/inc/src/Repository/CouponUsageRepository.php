<?php
declare(strict_types=1);

namespace Vie\Repository;

final class CouponUsageRepository extends AbstractRepository
{
    protected function tableName(): string
    {
        return 'vie_coupon_usage';
    }

    protected function fillable(): array
    {
        return [
            'coupon_id', 'order_id', 'user_email', 'discount',
        ];
    }

    protected function casts(): array
    {
        return [
            'id'        => 'int',
            'coupon_id' => 'int',
            'order_id'  => 'int',
            'discount'  => 'float',
        ];
    }

    protected function searchableColumns(): array
    {
        return ['user_email'];
    }

    protected function defaultSort(): array
    {
        return ['used_at' => 'DESC'];
    }

    public function availableSorts(): array
    {
        return ['used_at'];
    }

    protected function filterConfig(): array
    {
        return [
            'coupon_id' => ['type' => 'exact', 'column' => 'coupon_id'],
            'order_id'  => ['type' => 'exact', 'column' => 'order_id'],
        ];
    }

    public function create(array $data): array
    {
        global $wpdb;

        $insert = $this->filterFillable($data);
        $insert['used_at'] = current_time('mysql');

        $wpdb->insert($this->table(), $insert);

        if ($wpdb->insert_id === 0) {
            throw new RepositoryException("Insert failed: {$wpdb->last_error}");
        }

        return $this->findOrFail((int) $wpdb->insert_id);
    }

    public function findByOrderId(int $orderId): array
    {
        if ($orderId <= 0) {
            return [];
        }
        global $wpdb;
        $rows = $wpdb->get_results(
            $wpdb->prepare("SELECT * FROM {$this->table()} WHERE order_id = %d ORDER BY id ASC", $orderId),
            ARRAY_A
        );
        return array_map([$this, 'castRow'], $rows ?: []);
    }

    public function deleteById(int $id): bool
    {
        if ($id <= 0) {
            return false;
        }
        global $wpdb;
        $affected = $wpdb->query(
            $wpdb->prepare("DELETE FROM {$this->table()} WHERE id = %d", $id)
        );
        if ($affected === false) {
            throw new RepositoryException("Delete failed: {$wpdb->last_error}");
        }
        return (int) $affected === 1;
    }

    public function update(int $id, array $data): array
    {
        throw new RepositoryException('Coupon usage records cannot be updated');
    }

    public function delete(int $id): bool
    {
        throw new RepositoryException('Coupon usage records cannot be deleted');
    }
}
