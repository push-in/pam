<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */
$routes->get('plaintext', 'Bench::plaintext');
$routes->get('json', 'Bench::json');
$routes->get('db', 'Bench::db');
$routes->get('queries', 'Bench::queries');
$routes->get('fortunes', 'Bench::fortunes');
$routes->get('session', 'Bench::session');
$routes->post('upload', 'Bench::upload');
$routes->get('_runtime', 'Bench::runtime');
