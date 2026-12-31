<?php

namespace App\Support\ApiDocumentation;

use Knuckles\Camel\Extraction\ExtractedEndpointData;
use Knuckles\Scribe\Extracting\Strategies\Strategy;

class PortalMetadata extends Strategy
{
    public function __invoke(ExtractedEndpointData $endpointData, array $settings = []): ?array
    {
        $segments = explode('/', $endpointData->route->uri());
        $isAuth = ($segments[2] ?? null) === 'auth';
        $isSharedAuth = in_array(
            $endpointData->route->uri(),
            ['api/v1/auth/logout', 'api/v1/auth/me'],
            true
        );
        $isPublic = ($segments[2] ?? null) === 'public';
        $portal = $isPublic ? 'website' : ($isAuth ? ($isSharedAuth ? 'talent' : $segments[3]) : $segments[2]);
        $module = $isPublic ? ($segments[3] ?? 'general') : ($isAuth ? 'auth' : ($segments[3] ?? 'general'));
        if (
            ($portal === 'talent' && $module === 'application' && ($segments[5] ?? null) === 'quiz')
            || ($portal === 'admin' && $module === 'talent-applications'
                && (($segments[4] ?? null) === 'quiz-questions' || in_array($segments[5] ?? null, ['quiz', 'quiz-requirement'], true)))
        ) {
            $module = 'quizzes';
        }
        if ($portal === 'client' && $module === '{workspace}' && ($segments[4] ?? null) === 'notifications') {
            $module = 'notifications';
        }
        if ($portal === 'client' && in_array($module, ['workspaces', 'access-control'], true)) {
            $module = match (true) {
                in_array('trash', $segments, true) => 'trash',
                in_array('talent-marketplace', $segments, true) => 'talent-marketplace',
                in_array('talent-selections', $segments, true) => 'talent-selections',
                in_array('help-requests', $segments, true) => 'help-requests',
                in_array('hiring-requests', $segments, true) => 'hiring-requests',
                in_array('hiring-interviews', $segments, true) => 'hiring-interviews',
                in_array('hiring-request-items', $segments, true) => 'hiring-request-items',
                in_array('payments', $segments, true) || in_array('checkout', $segments, true) => 'payments',
                default => $module,
            };
        }

        if (! in_array($portal, PortalRouteMatcher::PORTALS, true)) {
            throw new \LogicException('Assign this API route to a documentation portal: '.$endpointData->route->uri());
        }

        $metadata = [
            'title' => $endpointData->metadata->title ?: EndpointNames::for($endpointData->route),
            'groupName' => $portal,
            'subgroup' => $module,
            'authenticated' => in_array('auth:sanctum', $endpointData->route->gatherMiddleware(), true),
        ];

        if ($isSharedAuth) {
            $metadata['description'] = 'Shared authentication endpoint for talent, client, and admin. Use the token for the relevant portal.';
        }

        if ($module === 'account') {
            $metadata['description'] = $endpointData->route->getActionMethod() === 'eligibility'
                ? 'Checks the authenticated account against the portal deletion rules before showing or submitting the delete action.'
                : 'Soft-deletes the authenticated account, revokes all tokens and devices, and keeps it restorable during the configured Trash retention period.';
        }

        if ($isAuth && in_array($endpointData->route->getActionMethod(), ['sendRestorationOtp', 'restore'], true)) {
            $metadata['description'] = $endpointData->route->getActionMethod() === 'sendRestorationOtp'
                ? 'Sends an OTP only when the matching talent or client account is currently deleted and remains inside its restoration period. The response does not reveal whether an account exists.'
                : 'Restores a deleted talent or client account after validating its one-time code. The user signs in normally after restoration.';
        }

        if ($portal === 'talent' && in_array($module, ['profile', 'onboarding'], true)
            && in_array($endpointData->httpMethods[0], ['POST', 'PATCH'], true)) {
            $metadata['description'] = match (true) {
                str_ends_with($endpointData->route->uri(), '/resume/parse') => 'Uploads a temporary PDF, DOC, or DOCX resume, returns autocomplete suggestions, and deletes the temporary file. This endpoint does not save the CV or update the talent profile.',
                str_ends_with($endpointData->route->uri(), '/profile/status') => 'Activates or deactivates the talent profile without disabling the user account. A deactivated profile cannot be evaluated and is hidden from the client marketplace and public talent showcase.',
                default => 'Use GET /api/v1/talent/onboarding/form-fields for the input keys enabled for the selected professional field. PATCH profile saves a partial draft; POST onboarding step validates the required backend rules before Next or Submit.',
            };
        }

        return $metadata;
    }
}
