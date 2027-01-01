<?php

declare(strict_types=1);

namespace Box\Mod\Cart\Repository;

use Box\Mod\Cart\Entity\Cart;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;
use FOSSBilling\Core\SortOptions;

class CartRepository extends EntityRepository
{
    public function findBySessionId(string $sessionId): ?Cart
    {
        $cart = $this->findOneBy(['sessionId' => $sessionId]);

        return $cart instanceof Cart ? $cart : null;
    }

    public function getSearchQueryBuilder(array $data): QueryBuilder
    {
        $sort = SortOptions::fromArray($data, ['id' => 'cart.id']);

        return $this->createQueryBuilder('cart')->orderBy('cart.id', $sort->isSorted() ? $sort->direction : \SortDirection::Ascending);
    }
}
