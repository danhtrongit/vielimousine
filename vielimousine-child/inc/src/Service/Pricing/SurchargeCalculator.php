<?php
declare(strict_types=1);

namespace Vie\Service\Pricing;

use Vie\DTO\ChildAssessment;
use Vie\Repository\SurchargePriceRepository;
use Vie\Repository\SurchargeRepository;

final class SurchargeCalculator
{
    private array $rules = [];
    private array $priceOverrides = [];
    private bool  $requiresQuote = false;
    /** @var string[] */
    private array $messages = [];

    public function __construct(
        private readonly int $roomId,
        private readonly array $nights,
        private readonly array $assessments,
        SurchargeRepository $surchargeRepo,
        SurchargePriceRepository $surchargePriceRepo,
    ) {
        $this->loadRules($surchargeRepo);
        $this->loadOverrides($surchargePriceRepo);
        $this->evaluateUnmatched();
    }

    public function requiresQuote(): bool
    {
        return $this->requiresQuote;
    }

    /** @return string[] */
    public function messages(): array
    {
        return $this->messages;
    }

    public function nightlyBreakdown(): array
    {
        $breakdown = [];
        foreach ($this->nights as $date) {
            $items = [];
            foreach ($this->assessments as $c) {
                if ($c->isFree || $c->treatedAsAdult) {
                    continue;
                }
                $rule = $this->findRule($c);
                if ($rule === null) {
                    continue;
                }
                if ((int) $rule['is_free'] === 1) {
                    continue;
                }
                $amount = $this->amountFor($rule, $date);
                if ($amount <= 0) {
                    continue;
                }
                $items[] = [
                    'label'  => (string) $rule['label'],
                    'age'    => $c->age,
                    'amount' => $amount,
                ];
            }
            $breakdown[$date] = $items;
        }
        return $breakdown;
    }

    public function total(): int
    {
        $total = 0;
        foreach ($this->nightlyBreakdown() as $items) {
            foreach ($items as $item) {
                $total += (int) $item['amount'];
            }
        }
        return $total;
    }

    public function totalForAssessment(ChildAssessment $c): int
    {
        if ($c->isFree || $c->treatedAsAdult) {
            return 0;
        }
        $rule = $this->findRule($c);
        if ($rule === null || (int) $rule['is_free'] === 1) {
            return 0;
        }
        $sum = 0;
        foreach ($this->nights as $date) {
            $sum += $this->amountFor($rule, $date);
        }
        return $sum;
    }

    private function findRule(ChildAssessment $c): ?array
    {
        foreach ($this->rules as $rule) {
            $ageOk = $c->age >= (int) $rule['age_from'] && $c->age <= (int) $rule['age_to'];
            if (!$ageOk) {
                continue;
            }
            $idxMin = (int) ($rule['child_index_min'] ?? 1);
            $idxMaxRaw = $rule['child_index_max'] ?? null;
            $idxOk = $c->childIndex >= $idxMin
                  && ($idxMaxRaw === null || $c->childIndex <= (int) $idxMaxRaw);
            if ($idxOk) {
                return $rule;
            }
        }
        return null;
    }

    private function amountFor(array $rule, string $date): int
    {
        $key = $rule['id'] . '|' . $date;
        if (isset($this->priceOverrides[$key])) {
            return (int) $this->priceOverrides[$key];
        }
        return (int) $rule['amount'];
    }

    private function loadRules(SurchargeRepository $repo): void
    {
        $result = $repo->all([
            'room_id'    => $this->roomId,
            'guest_type' => 'child',
            'is_active'  => 1,
            'sort'       => 'sort_order',
            'per_page'   => 100,
        ]);
        $rules = $result['data'] ?? [];
        // Sort by child_index_min DESC so more specific rules (idx=2,3...) match before generic (idx=1, unbounded).
        usort($rules, static function ($a, $b) {
            $aMin = (int) ($a['child_index_min'] ?? 1);
            $bMin = (int) ($b['child_index_min'] ?? 1);
            if ($aMin !== $bMin) {
                return $bMin <=> $aMin;
            }
            return (int) ($a['sort_order'] ?? 0) <=> (int) ($b['sort_order'] ?? 0);
        });
        $this->rules = $rules;
    }

    private function loadOverrides(SurchargePriceRepository $repo): void
    {
        if ($this->rules === [] || $this->nights === []) {
            return;
        }
        $ruleIds = array_map(static fn($r) => (int) $r['id'], $this->rules);
        $rows    = $repo->findOverridesByDateRange($ruleIds, $this->nights);
        foreach ($rows as $row) {
            $this->priceOverrides[$row['surcharge_id'] . '|' . $row['date']] = (int) $row['amount'];
        }
    }

    private function evaluateUnmatched(): void
    {
        if ($this->rules === []) {
            return;
        }
        foreach ($this->assessments as $c) {
            if ($c->isFree || $c->treatedAsAdult) {
                continue;
            }
            if ($this->findRule($c) === null) {
                $this->requiresQuote = true;
                $this->messages[]    = "Chưa có mức phụ thu cho bé {$c->age} tuổi — Liên hệ báo giá";
            }
        }
    }
}
