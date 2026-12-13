<?php

declare(strict_types=1);

namespace Ramon\PointSystem\Tests\unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ramon\PointSystem\Model\GroupOffer;

/**
 * Uma oferta de grupo restrita ao próprio grupo que ela concede some da loja
 * para quem ainda poderia comprá-la (issue #74). GroupOffer::withoutOwnGroup()
 * tira essa entrada antes de gravar e na migration de limpeza.
 */
class GroupOfferOwnGroupTest extends TestCase
{
    #[DataProvider('casos')]
    public function test_remove_o_proprio_grupo(mixed $entrada, int $grupo, ?array $esperado): void
    {
        $this->assertSame($esperado, GroupOffer::withoutOwnGroup($entrada, $grupo));
    }

    public static function casos(): array
    {
        return [
            'só o próprio grupo vira sem restrição' => [[5], 5, null],
            'mantém os outros grupos' => [[3, 5, 7], 5, [3, 7]],
            'sem o próprio grupo fica igual' => [[3, 7], 5, [3, 7]],
            'string JSON gravada no banco' => ['[5,8]', 5, [8]],
            'ids como texto' => [['5', '9'], 5, [9]],
            'nulo continua nulo' => [null, 5, null],
            'lista vazia vira nulo' => [[], 5, null],
            'string vazia vira nulo' => ['', 5, null],
            'descarta inválidos e repetidos' => [[0, -1, 'x', 4, 4], 5, [4]],
        ];
    }
}
