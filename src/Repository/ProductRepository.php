<?php
namespace App\Repository;
use App\Entity\Product;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
/** @extends ServiceEntityRepository<Product> */
class ProductRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $r) { parent::__construct($r, Product::class); }
    /** @return Product[] */
    public function findCatalog(?string $category): array
    {
        $qb = $this->createQueryBuilder('p')->orderBy('p.id', 'ASC');
        if ($category) { $qb->andWhere('p.category = :c')->setParameter('c', $category); }
        return $qb->getQuery()->getResult();
    }
}
