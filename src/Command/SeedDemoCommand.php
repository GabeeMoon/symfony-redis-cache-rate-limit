<?php
namespace App\Command;
use App\Entity\Product;
use App\Service\CatalogService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
#[AsCommand(name: 'app:seed', description: 'Reset the demo catalog, cache, stats and rate-limit counters')]
final class SeedDemoCommand extends Command
{
    public function __construct(private EntityManagerInterface $em, private CatalogService $catalog, private CacheItemPoolInterface $rateLimitPool) { parent::__construct(); }
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $tool = new SchemaTool($this->em);
        $meta = $this->em->getMetadataFactory()->getAllMetadata();
        try { $tool->dropSchema($meta); } catch (\Throwable) {}
        $tool->createSchema($meta);
        $rows = [
            ['KB-001','Mechanical Keyboard','peripherals',34900,42],['MS-002','Wireless Mouse','peripherals',12900,120],
            ['MN-003','27" 4K Monitor','displays',189900,15],['MN-004','24" Full HD Monitor','displays',89900,30],
            ['NB-005','Ultrabook 14"','computers',549900,8],['NB-006','Gaming Laptop 16"','computers',899900,5],
            ['HD-007','Noise-Cancelling Headphones','audio',79900,64],['HD-008','USB-C Headset','audio',24900,90],
            ['SSD-009','NVMe SSD 1TB','storage',54900,77],['SSD-010','NVMe SSD 2TB','storage',94900,33],
            ['DK-011','USB-C Docking Station','peripherals',64900,21],['CH-012','Ergonomic Chair','furniture',149900,12],
        ];
        foreach ($rows as [$sku,$name,$cat,$price,$stock]) { $this->em->persist(new Product($sku,$name,$cat,$price,$stock)); }
        $this->em->flush();
        $this->catalog->invalidate(); $this->catalog->resetStats(); $this->rateLimitPool->clear();
        $output->writeln('Seeded '.count($rows).' products; cache, stats and rate limits reset.');
        return Command::SUCCESS;
    }
}
