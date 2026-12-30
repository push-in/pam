<?php

declare(strict_types=1);

namespace App\Controllers;

use CodeIgniter\HTTP\ResponseInterface;
use PamBench\Bench as Work;

/** The routes of the matrix, as a CodeIgniter 4 application writes them: a controller, the response object, a view, its session. */
final class Bench extends BaseController
{
    public function plaintext(): ResponseInterface
    {
        return $this->response->setContentType('text/plain')->setBody(Work::PLAINTEXT);
    }

    public function json(): ResponseInterface
    {
        return $this->response->setJSON(['message' => Work::PLAINTEXT]);
    }

    public function db(): ResponseInterface
    {
        return $this->response->setJSON(Work::randomWorld());
    }

    public function queries(): ResponseInterface
    {
        return $this->response->setJSON(Work::worlds($this->request->getGet('n')));
    }

    public function fortunes(): ResponseInterface
    {
        return $this->response->setContentType('text/html')->setBody(view('fortunes', ['rows' => Work::fortunes()]));
    }

    public function session(): ResponseInterface
    {
        $session = session();
        $visits = (int) ($session->get('visits') ?? 0) + 1;
        $session->set('visits', $visits);

        return $this->response->setJSON(['visits' => $visits]);
    }

    public function upload(): ResponseInterface
    {
        return $this->response->setJSON(['sha256' => hash('sha256', (string) $this->request->getBody())]);
    }

    /** Not timed: the settings the gate compares, read in this worker. */
    public function runtime(): ResponseInterface
    {
        return $this->response->setJSON(Work::runtime() + ['environment' => ENVIRONMENT]);
    }
}
