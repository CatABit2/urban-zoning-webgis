<?php
declare(strict_types=1);

final class Ahp
{
    public static function calculate(array $matrix): array
    {
        $n = count($matrix);
        if ($n < 2) throw new InvalidArgumentException('Matriks AHP tidak valid.');
        $columns = array_fill(0, $n, 0.0);
        foreach ($matrix as $row) foreach ($row as $j => $value) $columns[$j] += (float) $value;

        $weights = [];
        for ($i = 0; $i < $n; $i++) {
            $sum = 0.0;
            for ($j = 0; $j < $n; $j++) $sum += $matrix[$i][$j] / $columns[$j];
            $weights[$i] = $sum / $n;
        }
        $lambda = 0.0;
        for ($i = 0; $i < $n; $i++) $lambda += $columns[$i] * $weights[$i];
        $ci = ($lambda - $n) / ($n - 1);
        $ri = [1 => 0.0, 2 => 0.0, 3 => 0.58, 4 => 0.90, 5 => 1.12, 6 => 1.24, 7 => 1.32, 8 => 1.41, 9 => 1.45][$n] ?? 1.49;
        return ['weights' => $weights, 'lambda_max' => $lambda, 'cr' => $ri === 0.0 ? 0.0 : $ci / $ri];
    }
}
