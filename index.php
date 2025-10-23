<?php
require_once __DIR__ . '/vendor/autoload.php';

$klein = new \Klein\Klein();

$klein->respond('GET', '/hello-world', function () {
    return 'Hello World!';
});

$klein->respond('GET', '/?', function () {
    return 'Hello World INDEX!';
});

$klein->respond('POST', '/hello-world/[i:id]', function ($request, $response, $service) {
    $service->validateParam('username', 'Please enter a valid username')->isLen(5, 64)->isChars('a-zA-Z0-9-');
    $service->validateParam('password')->notNull();
    $id = $request->param('id');


    return "Hello World! $id";
});

$klein->respond('DELETE', '/[i:id]', function ($request, $response, $service) {
    $id = $request->param('id');


    return "DELETE $id";
});

$klein->onError(function ($klein, $errorMessage, $type, $exception) {
    $klein->service()->flash($errorMessage);



    print_r("Tipo eccezione [" . $type . "] occorsa nel file [" . $exception->getFile() . "] alla linea [" . $exception->getLine() . "]");
            
});

$klein->onHttpError(function ($code, $router)  {
    $router->response()->header('location', '/');


    /*
    $router->response()->header('Content-Type', 'application/json')
            ->body(json_encode(array('error' => "HTTP Error $code")))
            ->send();
            */
});


$klein->dispatch();