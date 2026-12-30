<?php

declare(strict_types=1);

namespace App\Controller;

use PamBench\Bench;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Runtime\RunnerInterface;
use Twig\Environment;

/** The routes of the matrix, as a Symfony application writes them: attributes, HttpFoundation, Twig. */
final class BenchController
{
    public function __construct(private readonly Environment $twig)
    {
    }

    #[Route('/plaintext', methods: ['GET'])]
    public function plaintext(): Response
    {
        return new Response(Bench::PLAINTEXT, 200, ['Content-Type' => 'text/plain']);
    }

    #[Route('/json', methods: ['GET'])]
    public function json(): JsonResponse
    {
        return new JsonResponse(['message' => Bench::PLAINTEXT]);
    }

    #[Route('/db', methods: ['GET'])]
    public function db(): JsonResponse
    {
        return new JsonResponse(Bench::randomWorld());
    }

    #[Route('/queries', methods: ['GET'])]
    public function queries(Request $request): JsonResponse
    {
        return new JsonResponse(Bench::worlds($request->query->get('n', '1')));
    }

    #[Route('/fortunes', methods: ['GET'])]
    public function fortunes(): Response
    {
        return new Response(
            $this->twig->render('fortunes.html.twig', ['rows' => Bench::fortunes()]),
            200,
            ['Content-Type' => 'text/html; charset=utf-8'],
        );
    }

    #[Route('/session', methods: ['GET'])]
    public function session(Request $request): JsonResponse
    {
        $session = $request->getSession();
        $visits = (int) $session->get('visits', 0) + 1;
        $session->set('visits', $visits);

        return new JsonResponse(['visits' => $visits]);
    }

    #[Route('/upload', methods: ['POST'])]
    public function upload(Request $request): JsonResponse
    {
        return new JsonResponse(['sha256' => hash('sha256', $request->getContent())]);
    }

    /** Not timed: the settings the gate compares, read in this worker. */
    #[Route('/_runtime', methods: ['GET'])]
    public function runtime(): JsonResponse
    {
        return new JsonResponse(Bench::runtime() + ['runner' => self::runner()]);
    }

    /** The symfony/runtime runner serving this worker (none under PHP-FPM, Runner with pam-symfony-runtime). */
    private static function runner(): string
    {
        foreach (get_declared_classes() as $class) {
            if (is_subclass_of($class, RunnerInterface::class)
                && !str_ends_with($class, '\\HttpKernelRunner') && !str_ends_with($class, '\\ResponseRunner')) {
                return $class;
            }
        }

        return 'none';
    }
}
