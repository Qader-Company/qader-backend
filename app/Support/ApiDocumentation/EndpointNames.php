<?php

namespace App\Support\ApiDocumentation;

use Illuminate\Routing\Route;
use Illuminate\Support\Str;

class EndpointNames
{
    public static function for(Route $route): string
    {
        $parts = array_slice(explode('/', $route->uri()), 2);
        $method = $route->methods()[0];
        $isPublicJobs = ($parts[0] ?? null) === 'public' && ($parts[1] ?? null) === 'jobs';

        if ($parts[0] === 'auth') {
            return match ($route->getActionMethod()) {
                'register' => 'Register',
                'login' => 'Login',
                'socialLogin' => 'Social Login',
                'logout' => 'Logout',
                'me' => 'Get Current User',
                'refresh' => 'Refresh Token',
                'sendOtp' => 'Send OTP',
                'verifyEmail' => 'Verify Email',
                'verifyPasswordReset' => 'Verify Password Reset OTP',
                'resetPassword' => 'Reset Password',
                'update' => 'Update Device Token',
                'sendRestorationOtp' => 'Send Account Restoration OTP',
                'restore' => 'Restore Account',
                default => Str::headline($route->getActionMethod()),
            };
        }

        $portal = array_shift($parts);
        $module = $parts[0];
        if ($module === '{workspace}' && ($parts[1] ?? null) === 'notifications') {
            $module = 'notifications'; // Client notifications: /client/{workspace}/notifications.
        }

        if ($module === 'dashboard') {
            return str_ends_with($route->uri(), '/options')
                ? 'List Admin Dashboard Options'
                : 'Get Admin Dashboard';
        }

        if ($module === 'search' || ($portal === 'client' && ($parts[2] ?? null) === 'search')) {
            return 'Search '.Str::headline($portal).' Portal';
        }

        if ($module === 'notifications') {
            return match ($route->getActionMethod()) {
                'index' => 'List Notifications',
                'unreadCount' => 'Get Unread Notification Count',
                'types' => 'List Notification Types',
                'markAsRead' => 'Mark Notification as Read',
                'markAllAsRead' => 'Mark All Notifications as Read',
                default => Str::headline($route->getActionMethod()),
            };
        }

        if ($module === 'account') {
            return match ($route->getActionMethod()) {
                'eligibility' => 'Check Account Deletion Eligibility',
                'destroy' => 'Delete Account',
                default => Str::headline($route->getActionMethod()),
            };
        }

        if ($module === 'profile') {
            if (($parts[1] ?? '') === 'media') {
                return 'Download Profile Media';
            }

            if (($parts[1] ?? '') === 'evaluation') {
                return 'Get Talent Evaluation';
            }

            if (($parts[1] ?? '') === 'status') {
                return 'Update Talent Profile Status';
            }

            return $method === 'GET' ? 'Get Profile' : 'Update Profile';
        }

        if ($module === 'onboarding') {
            return match ($parts[1] ?? '') {
                '' => 'Get Onboarding Progress',
                'form-fields' => 'Get Onboarding Form Fields',
                'resume' => 'Parse Resume for Autocomplete',
                'professional-field' => 'Select Professional Field',
                'application' => 'Get Application',
                default => 'Save '.Str::headline($parts[1]),
            };
        }

        if ($module === 'application') {
            if (($parts[2] ?? null) === 'quiz') {
                return match ($route->getActionMethod()) {
                    'show' => 'Get Application Quiz',
                    'start' => 'Start Application Quiz',
                    'saveAnswers' => 'Save Quiz Answers',
                    'submit' => 'Submit Application Quiz',
                    default => Str::headline($route->getActionMethod()),
                };
            }

            return match ($route->getActionMethod()) {
                'options' => 'List Talent Application Options',
                'show' => 'Get Talent Application Status',
                'selectInterviewSlot' => 'Confirm Interview Slot',
                'rejectInterviewSlots' => 'Reject All Interview Slots',
                'cancelInterview' => 'Cancel Interview and Request New Slots',
                default => Str::headline($route->getActionMethod()),
            };
        }

        if ($module === 'talent-applications') {
            if (($parts[1] ?? null) === 'quiz-questions') {
                return match ($route->getActionMethod()) {
                    'index' => 'List Quiz Questions',
                    'show' => 'Get Quiz Question',
                    'store' => 'Create Quiz Question',
                    'update' => 'Update Quiz Question',
                    'destroy' => 'Delete Quiz Question',
                    default => Str::headline($route->getActionMethod()),
                };
            }

            return match ($route->getActionMethod()) {
                'scopes' => 'List Talent Application Scopes',
                'sortOptions' => 'List Talent Application Sort Options',
                'statuses' => 'List Talent Application Statuses',
                'evaluationTipPriorities' => 'List Evaluation Tip Priorities',
                'reapplyPolicies' => 'List Reapply Policies',
                'interviewTypes' => 'List Interview Types',
                'interviewModes' => 'List Interview Modes',
                'interviewStatuses' => 'List Interview Statuses',
                'interviewSlotStatuses' => 'List Interview Slot Statuses',
                'index' => 'List Talent Applications',
                'reviewers' => 'List Available Reviewers',
                'show' => 'Get Talent Application',
                'downloadCv' => 'Download Submitted CV',
                'reviewerHistory' => 'Get Reviewer Assignment History',
                'activity' => 'Get Talent Application Activity',
                'assignReviewer' => 'Assign Talent Application Reviewer',
                'startReview' => 'Start Talent Application Review',
                'saveEvaluation' => 'Save Talent Evaluation',
                'updateQuizRequirement' => 'Update Application Quiz Requirement',
                'showQuiz' => 'Get Application Quiz Attempt',
                'reject' => 'Reject Talent Application',
                'accept' => 'Accept Talent Application',
                'scheduleInterview' => 'Schedule Talent Interview',
                'replaceInterviewSlots' => 'Offer Replacement Interview Slots',
                default => Str::headline($route->getActionMethod()),
            };
        }

        if ($module === 'interviews') {
            return match ($route->getActionMethod()) {
                'index' => 'List Interviews',
                'show' => 'Get Interview Details',
                'start' => 'Start Interview',
                'complete' => 'Complete Interview',
                'saveEvaluation' => 'Save Interview Evaluation',
                default => Str::headline($route->getActionMethod()),
            };
        }

        if ($module === 'talents') {
            return match ($route->getActionMethod()) {
                'index' => 'List Talents',
                'show' => 'Get Talent Details',
                'addToBlacklist' => 'Add Talent to Blacklist',
                'removeFromBlacklist' => 'Remove Talent from Blacklist',
                'editReapply' => 'Edit Talent Reapply Period',
                default => Str::headline($route->getActionMethod()),
            };
        }

        if ($module === 'platform-settings') {
            return match ($route->getActionMethod()) {
                'index' => 'Get Platform Settings',
                'updateHiring' => 'Update Hiring Settings',
                'updateTalentEvaluation' => 'Update Talent Evaluation Settings',
                'updateTrash' => 'Update Trash Settings',
                'updatePlatform' => 'Update General Platform Settings',
                'updateWebsite' => 'Update Website Settings',
                'updateMarketplace' => 'Update Talent Marketplace Settings',
                'updatePaidServices' => 'Update Paid Services Settings',
                default => Str::headline($route->getActionMethod()),
            };
        }

        if ($module === 'website') {
            return match ($route->getActionMethod()) {
                'settings' => 'Get Public Website Settings',
                'faqs' => 'List Public Website FAQs',
                'partners' => 'List Public Website Partners',
                'testimonials' => 'List Public Website Testimonials',
                'talentShowcase' => 'List Public Website Talent Showcase',
                'index' => match (true) {
                    str_contains($route->uri(), '/faqs') => 'List Website FAQs',
                    str_contains($route->uri(), '/partners') => 'List Website Partners',
                    default => 'List Website Testimonials',
                },
                'show' => match (true) {
                    str_contains($route->uri(), '/faqs') => 'Get Website FAQ',
                    str_contains($route->uri(), '/partners') => 'Get Website Partner',
                    default => 'Get Website Testimonial',
                },
                'store' => match (true) {
                    str_contains($route->uri(), '/faqs') => 'Create Website FAQ',
                    str_contains($route->uri(), '/partners') => 'Create Website Partner',
                    default => 'Create Website Testimonial',
                },
                'update' => match (true) {
                    str_contains($route->uri(), '/faqs') => 'Update Website FAQ',
                    str_contains($route->uri(), '/partners') => 'Update Website Partner',
                    default => 'Update Website Testimonial',
                },
                'destroy' => match (true) {
                    str_contains($route->uri(), '/faqs') => 'Delete Website FAQ',
                    str_contains($route->uri(), '/partners') => 'Delete Website Partner',
                    default => 'Delete Website Testimonial',
                },
                default => Str::headline($route->getActionMethod()),
            };
        }

        if ($module === 'hiring-support-requests') {
            return $route->getActionMethod() === 'store'
                ? 'Submit Hiring Support Request'
                : Str::headline($route->getActionMethod());
        }

        if ($module === 'trash' || in_array('trash', $parts, true)) {
            $resource = Str::headline((string) ($route->defaults['trashResource'] ?? 'Item'));

            return match ($route->getActionMethod()) {
                'index' => "List Deleted {$resource}",
                'restore' => "Restore {$resource}",
                'remove' => "Remove {$resource} from Trash",
                'workspaces' => 'List Deleted Workspaces',
                'restoreWorkspace' => 'Restore Workspace',
                'removeWorkspace' => 'Remove Workspace from Trash',
                'team' => 'List Deleted Workspace Members',
                'restoreMember' => 'Restore Workspace Member',
                'removeMember' => 'Remove Workspace Member from Trash',
                'roles' => 'List Deleted Workspace Roles',
                'restoreRole' => 'Restore Workspace Role',
                'removeRole' => 'Remove Workspace Role from Trash',
                default => Str::headline($route->getActionMethod()),
            };
        }

        if ($module === 'talent-review-faqs') {
            return match ($route->getActionMethod()) {
                'screenStates' => 'List Talent Review FAQ Screen States',
                'index' => 'List Talent Review FAQs',
                'show' => 'Get Talent Review FAQ',
                'store' => 'Create Talent Review FAQ',
                'update' => 'Update Talent Review FAQ',
                'destroy' => 'Delete Talent Review FAQ',
                default => Str::headline($route->getActionMethod()),
            };
        }

        if ($module === 'workspaces') {
            if (str_contains($route->uri(), '/help-requests')) {
                return match ($route->getActionMethod()) {
                    'options' => 'List Help Request Options',
                    'store' => 'Request Qader Assistance',
                    default => Str::headline($route->getActionMethod()),
                };
            }

            if (str_contains($route->uri(), '/hiring-requests') || str_contains($route->uri(), '/hiring-request-items') || str_contains($route->uri(), '/hiring-interviews') || str_contains($route->uri(), '/hired-talents')) {
                return match ($route->getActionMethod()) {
                    'index' => str_contains($route->uri(), '/hired-talents') ? 'List Hired Talents' : 'List Hiring Requests',
                    'store' => 'Confirm and Submit Hiring Request',
                    'show' => str_contains($route->uri(), '/hired-talents/') ? 'Get Hired Talent' : 'Get Hiring Request',
                    'interview' => 'Get Hiring Interview',
                    'acceptInterviewSchedule' => 'Accept Hiring Interview Time',
                    'requestInterviewScheduleChange' => 'Request a New Hiring Interview Time',
                    'apologizeForInterview' => 'Apologize for Hiring Interview',
                    'decision' => 'Submit Post-Interview Talent Decision',
                    'hold' => 'Hold Hiring Item',
                    'resume' => 'Resume Hiring Item',
                    'cancel' => 'Cancel Hiring Item',
                    'suggestedReplacements' => 'List Suggested Talent Replacements',
                    default => Str::headline($route->getActionMethod()),
                };
            }

            return match ($route->getActionMethod()) {
                '__invoke' => 'List Workspace Options',
                'index' => match (true) {
                    str_contains($route->uri(), '/talent-marketplace') => 'Explore Talent Marketplace',
                    str_contains($route->uri(), '/talent-selections') => 'List Selected Talents',
                    str_contains($route->uri(), '/members') => 'List Workspace Members',
                    str_contains($route->uri(), '/roles') => 'List Workspace Roles',
                    default => 'List Workspaces',
                },
                'store' => match (true) {
                    str_contains($route->uri(), '/talent-selections') => 'Add Talent to Squad',
                    str_contains($route->uri(), '/members') => 'Create Workspace Member',
                    str_contains($route->uri(), '/roles') => 'Create Workspace Role',
                    default => 'Create Workspace',
                },
                'show' => match (true) {
                    str_contains($route->uri(), '/talent-marketplace/') => 'View Talent Profile',
                    str_contains($route->uri(), '/members/') => 'Get Workspace Member',
                    str_contains($route->uri(), '/roles/') => 'Get Workspace Role',
                    default => 'Get Workspace',
                },
                'update' => match (true) {
                    str_contains($route->uri(), '/members/') => 'Update Workspace Member',
                    str_contains($route->uri(), '/roles/') => 'Update Workspace Role',
                    default => 'Update Workspace',
                },
                'permissions' => 'List Workspace Permissions', 'status' => 'Update Workspace Role Status',
                'filters' => 'List Talent Marketplace Filters',
                'expertOpinion' => 'Get Qader Expert Opinion',
                'checkout' => str_contains($route->uri(), 'expert-opinion') ? 'Purchase Qader Expert Opinion' : 'Purchase Talent Evaluation',
                'dashboard' => 'Get Workspace Dashboard',
                'taxCard' => 'View or Download Workspace Tax Card',
                'destroy' => match (true) {
                    str_contains($route->uri(), '/talent-selections/') => 'Remove Talent from Squad',
                    str_contains($route->uri(), '/members/') => 'Remove Workspace Member',
                    default => 'Delete Workspace Role',
                },
                default => Str::headline($route->getActionMethod()),
            };
        }

        if ($module === 'payments') {
            return match ($route->getActionMethod()) {
                'checkout' => str_contains($route->uri(), 'expert-opinion')
                    ? 'Purchase Qader Expert Opinion'
                    : 'Purchase Talent Evaluation',
                'show' => 'Get Payment Status',
                default => Str::headline($route->getActionMethod()),
            };
        }

        if ($module === 'clients') {
            return match ($route->getActionMethod()) {
                'options' => 'List Client Management Options',
                'index' => 'List Clients',
                'show' => 'Get Client',
                'suspend' => 'Suspend Client',
                'reactivate' => 'Reactivate Client',
                'destroy' => 'Delete Client',
                'workspaces' => 'List Client Workspaces',
                'workspace' => 'Get Client Workspace',
                'activateWorkspace' => 'Activate Client Workspace',
                'deactivateWorkspace' => 'Deactivate Client Workspace',
                'destroyWorkspace' => 'Delete Client Workspace',
                'taxCard' => 'View or Download Workspace Tax Card',
                'members' => 'List Client Workspace Team',
                'destroyMember' => 'Remove Client Workspace Team Member',
                default => Str::headline($route->getActionMethod()),
            };
        }

        if ($module === 'help-requests') {
            return match ($route->getActionMethod()) {
                'options' => 'List Help Request Options',
                'index' => 'List Help Requests',
                'assignees' => 'List Help Request Assignees',
                'assign' => 'Assign Help Requests',
                'show' => 'Get Help Request',
                'reassign' => 'Reassign Help Request',
                'start' => 'Start Handling Help Request',
                'storeNote' => 'Add Help Request Internal Note',
                'hiringRequests' => 'List Hiring Requests for Help Request Closure',
                'close' => 'Close Help Request',
                default => Str::headline($route->getActionMethod()),
            };
        }

        if ($module === 'hiring-requests') {
            return match ($route->getActionMethod()) {
                '__invoke' => 'List Hiring Request Options',
                'index' => 'List Hiring Requests',
                'assignees' => 'List Hiring Request Assignees',
                'show' => 'Get Hiring Request',
                'assign' => 'Assign Hiring Request',
                'reassign' => 'Reassign Hiring Request',
                'start' => 'Start Hiring Request',
                'complete' => 'Complete Hiring Request',
                'sendOffer' => 'Send Revised Offer',
                'respondOnBehalf' => 'Respond to Offer on Behalf',
                'proposeInterview' => 'Schedule Hiring Interview',
                'respondToInterviewOnBehalf' => 'Respond to Hiring Interview on Behalf',
                'confirmInterview' => 'Confirm Hiring Interview',
                'startInterview' => 'Start Hiring Interview',
                'completeInterview' => 'Complete Hiring Interview',
                'decisionOnBehalf' => 'Record Hiring Decision on Behalf',
                'withdrawDecisionOnBehalf' => 'Cancel Hiring Decision on Behalf',
                'hold' => 'Hold Hiring Item',
                'resume' => 'Resume Hiring Item',
                'cancel' => 'Cancel Hiring Item',
                default => Str::headline($route->getActionMethod()),
            };
        }

        if ($module === 'contract-types') {
            return match ($route->getActionMethod()) {
                'index' => 'List Contract Types',
                'show' => 'Get Contract Type Configuration',
                'update' => 'Update Contract Type Configuration',
                'status' => 'Update Contract Type Status',
                default => Str::headline($route->getActionMethod()),
            };
        }

        if (in_array($module, ['hiring-offers', 'hiring-interviews', 'hiring-request-items'], true)) {
            return match ($route->getActionMethod()) {
                'options' => 'List Hiring Offer Options',
                'index' => 'List Hiring Offers',
                'show' => 'Get Hiring Offer',
                'accept' => 'Accept Hiring Offer',
                'reject' => 'Reject Hiring Offer',
                'counter' => 'Send Counter Offer',
                'interview' => 'Get Hiring Interview',
                'acceptInterviewSchedule' => 'Accept Hiring Interview Time',
                'requestInterviewScheduleChange' => 'Request a New Hiring Interview Time',
                'apologizeForInterview' => 'Apologize for Hiring Interview',
                default => Str::headline($route->getActionMethod()),
            };
        }

        if ($module === 'access-control' && str_contains($route->uri(), '/client/access-control/workspaces/')) {
            return match ($route->getActionMethod()) {
                'permissions' => 'List Workspace Permissions',
                'index' => 'List Workspace Roles',
                'store' => 'Create Workspace Role',
                'show' => 'Get Workspace Role',
                'update' => 'Update Workspace Role',
                'status' => 'Update Workspace Role Status',
                'destroy' => 'Delete Workspace Role',
                default => Str::headline($route->getActionMethod()),
            };
        }

        if ($module === 'job-forms' || $isPublicJobs) {
            $isSubmissionRoute = str_contains($route->uri(), '/submissions');

            return match ($route->getActionMethod()) {
                'publishingStatuses' => 'List Job Form Publishing Statuses',
                'submissionStatuses' => 'List Job Form Submission Statuses',
                'workTypes' => 'List Job Work Types',
                'workModes' => 'List Job Work Modes',
                'experienceRanges' => 'List Job Experience Ranges',
                'filters' => 'List Public Job Filters',
                'index' => $isPublicJobs
                    ? 'Explore Open Positions'
                    : ($isSubmissionRoute ? 'List Job Form Submissions' : 'List Job Forms'),
                'store' => 'Create Job Form',
                'show' => $isPublicJobs
                    ? 'Get Public Job Details'
                    : ($isSubmissionRoute ? 'Get Job Form Submission' : 'Get Job Form'),
                'update' => 'Update Job Form', 'publish' => 'Publish Job Form', 'activation' => 'Update Job Form Activation',
                'applicationForm' => 'Get Public Job Application Form', 'submit' => 'Submit Public Job Application',
                'export' => 'Export Job Form Submissions', 'downloadCv' => 'Download Applicant CV', 'startHiring' => 'Start Hiring Process',
                'destroy' => str_contains($route->uri(), 'submissions') ? 'Delete Job Form Submission' : 'Delete Job Form',
                default => Str::headline($route->getActionMethod()),
            };
        }

        if ($module === 'fields' && ($parts[1] ?? '') === 'form-fields') {
            return 'Get Professional Field Form Configuration';
        }

        $resource = in_array($module, ['master-data', 'access-control'], true) ? $parts[1] : $module;
        $resource = $resource === 'fields' ? 'professional-fields' : $resource;
        $singular = Str::headline(Str::singular($resource));

        if (end($parts) === 'status') {
            return 'Update '.$singular.' Status';
        }

        return match ($method) {
            'GET' => str_contains($route->uri(), '{') ? 'Get '.$singular : 'List '.Str::headline($resource),
            'POST' => 'Create '.$singular,
            'PUT', 'PATCH' => 'Update '.$singular,
            'DELETE' => 'Delete '.$singular,
            default => Str::headline($route->getActionMethod()),
        };
    }
}
