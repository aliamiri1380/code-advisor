<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Workspace\RepositoryGateway;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

abstract class GatewayTool extends Tool
{
    protected function gateway(): RepositoryGateway
    {
        return app(RepositoryGateway::class);
    }

    protected function user(): User
    {
        $user = auth()->user();
        if (! $user instanceof User || ! $user->tokenCan('read')) {
            throw new AuthenticationException('A valid API key is required.');
        }

        return $user;
    }

    protected function respond(callable $callback): Response|ResponseFactory
    {
        try {
            $result = $callback($this->user(), $this->gateway());
            if ($result === []) {
                $result = ['results' => []];
            } elseif (array_is_list($result)) {
                $result = ['results' => $result];
            }

            return Response::structured($result);
        } catch (ValidationException $exception) {
            return Response::error(collect($exception->errors())->flatten()->first() ?? 'Invalid input.');
        } catch (HttpExceptionInterface $exception) {
            return Response::error($exception->getMessage() ?: 'The request could not be completed.');
        } catch (ModelNotFoundException) {
            return Response::error('Resource not found.');
        } catch (AuthenticationException $exception) {
            return Response::error($exception->getMessage());
        } catch (\Throwable $exception) {
            report($exception);

            return Response::error('The request could not be completed.');
        }
    }
}
