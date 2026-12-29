<?php
namespace App\Entity;
use App\Repository\ProductRepository;
use Doctrine\ORM\Mapping as ORM;
#[ORM\Entity(repositoryClass: ProductRepository::class)]
class Product
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column] private ?int $id = null;
    public function __construct(
        #[ORM\Column(length: 32, unique: true)] private string $sku,
        #[ORM\Column(length: 120)] private string $name,
        #[ORM\Column(length: 60)] private string $category,
        #[ORM\Column] private int $priceCents,
        #[ORM\Column] private int $stock,
    ) {}
    public function getId(): ?int { return $this->id; }
    public function getSku(): string { return $this->sku; }
    public function getName(): string { return $this->name; }
    public function getCategory(): string { return $this->category; }
    public function getPriceCents(): int { return $this->priceCents; }
    public function getStock(): int { return $this->stock; }
    public function setPriceCents(int $v): void { $this->priceCents = $v; }
    public function setStock(int $v): void { $this->stock = $v; }
    public function toArray(): array { return ['id'=>$this->id,'sku'=>$this->sku,'name'=>$this->name,'category'=>$this->category,'priceCents'=>$this->priceCents,'stock'=>$this->stock]; }
}
