<?php

declare(strict_types=1);

namespace Tests\Unit\LauLamanApps\ReceiptPrinter\Symfony;

use LauLamanApps\ReceiptPrinter\Application\Printer;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Server\CloudPrntServer;
use LauLamanApps\ReceiptPrinter\Symfony\Controller\CloudPrntController;
use LauLamanApps\ReceiptPrinter\Symfony\LauLamanAppsReceiptPrinterBundle;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;

final class CloudPrntIntegrationTest extends TestCase
{
    private const MAC = '00:11:62:aa:bb:cc';

    private string $queueDir;

    protected function setUp(): void
    {
        $this->queueDir = sys_get_temp_dir() . '/cloudprnt-bundle-test-' . uniqid();
    }

    protected function tearDown(): void
    {
        if (is_dir($this->queueDir)) {
            foreach (new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->queueDir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            ) as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->queueDir);
        }
    }

    private function compileContainer(): ContainerBuilder
    {
        $bundle = new LauLamanAppsReceiptPrinterBundle();

        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $container->setParameter('kernel.debug', false);

        $extension = $bundle->getContainerExtension();
        $container->registerExtension($extension);
        $container->loadFromExtension($extension->getAlias(), [
            'cloudprnt' => ['enabled' => true, 'queue_dir' => $this->queueDir],
            'printers' => [
                'front_desk' => [
                    'model' => 'mC-Print2',
                    'paper' => 'small',
                    'transport' => ['type' => 'cloudprnt', 'mac' => self::MAC],
                ],
            ],
        ]);
        $bundle->build($container);
        $container->compile();

        return $container;
    }

    #[Test]
    public function itRegistersTheCloudPrntServices(): void
    {
        $container = $this->compileContainer();

        $this->assertInstanceOf(CloudPrntServer::class, $container->get('laulamanapps_receipt_printer.cloudprnt.server'));
        $this->assertInstanceOf(CloudPrntController::class, $container->get(CloudPrntController::class));
    }

    #[Test]
    public function itPrintsThroughTheFullCloudPrntRoundTrip(): void
    {
        $container = $this->compileContainer();

        /** @var Printer $printer */
        $printer = $container->get(Printer::class);
        /** @var CloudPrntController $controller */
        $controller = $container->get(CloudPrntController::class);

        // 1. The application prints a receipt: the job lands in the queue.
        $receipt = \LauLamanApps\ReceiptPrinter\Domain\ReceiptBuilder::create()
            ->text('CloudPRNT test')
            ->cut(partial: true)
            ->build();
        $printer->print($receipt);

        // 2. The printer polls and is offered the job.
        $poll = $controller->poll(Request::create('/cloudprnt', 'POST', content: json_encode([
            'printerMAC' => self::MAC,
            'statusCode' => '200%20OK',
            'printingInProgress' => false,
        ])));
        $pollData = json_decode((string) $poll->getContent(), true);

        $this->assertTrue($pollData['jobReady']);
        $this->assertSame(['application/vnd.star.starprnt'], $pollData['mediaTypes']);
        $token = $pollData['jobToken'];

        // 3. The printer downloads the job.
        $job = $controller->getJob(Request::create('/cloudprnt', 'GET', [
            'mac' => self::MAC,
            'token' => $token,
            'type' => 'application/vnd.star.starprnt',
        ]));

        $this->assertSame('application/vnd.star.starprnt', $job->headers->get('Content-Type'));
        $this->assertStringContainsString('CloudPRNT test', (string) $job->getContent());

        // 4. The printer confirms; the queue is now empty.
        $controller->confirmJob(Request::create(
            '/cloudprnt?' . http_build_query(['mac' => self::MAC, 'token' => $token, 'code' => '200 OK']),
            'DELETE'
        ));

        $poll = $controller->poll(Request::create('/cloudprnt', 'POST', content: json_encode([
            'printerMAC' => self::MAC,
        ])));

        $this->assertFalse(json_decode((string) $poll->getContent(), true)['jobReady']);
    }

    #[Test]
    public function itReturns404WhenNoJobIsQueued(): void
    {
        $container = $this->compileContainer();

        /** @var CloudPrntController $controller */
        $controller = $container->get(CloudPrntController::class);

        $response = $controller->getJob(Request::create('/cloudprnt', 'GET', ['mac' => self::MAC]));

        $this->assertSame(404, $response->getStatusCode());
    }

    #[Test]
    public function itRejectsAnInvalidPollBody(): void
    {
        $container = $this->compileContainer();

        /** @var CloudPrntController $controller */
        $controller = $container->get(CloudPrntController::class);

        $response = $controller->poll(Request::create('/cloudprnt', 'POST', content: 'not-json'));

        $this->assertSame(400, $response->getStatusCode());
    }

    #[Test]
    public function itWiresTheDoctrineQueueWhenConfigured(): void
    {
        $bundle = new LauLamanAppsReceiptPrinterBundle();

        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $container->setParameter('kernel.debug', false);

        $extension = $bundle->getContainerExtension();
        $container->registerExtension($extension);
        $container->loadFromExtension($extension->getAlias(), [
            'cloudprnt' => ['enabled' => true, 'queue' => 'doctrine'],
            'printers' => [],
        ]);
        $bundle->build($container);

        // Stand in for DoctrineBundle's entity manager service.
        $container->register('doctrine.orm.entity_manager', \Doctrine\ORM\EntityManagerInterface::class)
            ->setSynthetic(true)
            ->setPublic(true);

        // The queue service is private; expose it for this assertion.
        $container->addCompilerPass(new class implements \Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                $container->getDefinition('laulamanapps_receipt_printer.cloudprnt.queue')->setPublic(true);
            }
        });

        $container->compile();
        $container->set('doctrine.orm.entity_manager', $this->createMock(\Doctrine\ORM\EntityManagerInterface::class));

        $this->assertInstanceOf(
            \LauLamanApps\ReceiptPrinter\CloudPrnt\Queue\Doctrine\DoctrinePrintJobQueue::class,
            $container->get('laulamanapps_receipt_printer.cloudprnt.queue')
        );
    }

    #[Test]
    public function itThrowsForACloudPrntPrinterWhenCloudPrntIsDisabled(): void
    {
        $bundle = new LauLamanAppsReceiptPrinterBundle();

        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $container->setParameter('kernel.debug', false);

        $extension = $bundle->getContainerExtension();
        $container->registerExtension($extension);
        $container->loadFromExtension($extension->getAlias(), [
            'printers' => [
                'front_desk' => [
                    'model' => 'mC-Print2',
                    'paper' => 'small',
                    'transport' => ['type' => 'cloudprnt', 'mac' => self::MAC],
                ],
            ],
        ]);
        $bundle->build($container);
        $container->compile();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/CloudPRNT is not enabled/');

        $container->get(Printer::class);
    }
}
