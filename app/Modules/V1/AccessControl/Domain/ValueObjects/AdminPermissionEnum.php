<?php

namespace App\Modules\V1\AccessControl\Domain\ValueObjects;

use App\Modules\V1\AccessControl\Domain\ValueObjects\Concerns\InteractsWithPermissions;
use App\Modules\V1\AccessControl\Domain\ValueObjects\Contracts\PermissionDefinition;
use App\Modules\V1\Users\Domain\ValueObjects\PortalTypeEnum;

enum AdminPermissionEnum: string implements PermissionDefinition
{
    use InteractsWithPermissions;

    case ACCESS_CONTROL_VIEW = 'admin.access-control.view';
    case ACCESS_CONTROL_MANAGE_ROLES = 'admin.access-control.manage-roles';

    case ADMINS_VIEW = 'admin.admins.view';
    case ADMINS_MANAGE = 'admin.admins.manage';
    case ADMINS_DELETE = 'admin.admins.delete';

    case COUNTRIES_VIEW = 'admin.countries.view';
    case COUNTRIES_MANAGE = 'admin.countries.manage';

    case CITIES_VIEW = 'admin.cities.view';
    case CITIES_MANAGE = 'admin.cities.manage';

    case LANGUAGES_VIEW = 'admin.languages.view';
    case LANGUAGES_MANAGE = 'admin.languages.manage';

    case PROFESSIONAL_FIELDS_VIEW = 'admin.professional-fields.view';
    case PROFESSIONAL_FIELDS_MANAGE = 'admin.professional-fields.manage';

    case JOB_TITLES_VIEW = 'admin.job-titles.view';
    case JOB_TITLES_MANAGE = 'admin.job-titles.manage';

    case SKILLS_VIEW = 'admin.skills.view';
    case SKILLS_MANAGE = 'admin.skills.manage';

    case TOOLS_VIEW = 'admin.tools.view';
    case TOOLS_MANAGE = 'admin.tools.manage';

    case CURRENCIES_VIEW = 'admin.currencies.view';
    case CURRENCIES_MANAGE = 'admin.currencies.manage';

    case INDUSTRIES_VIEW = 'admin.industries.view';
    case INDUSTRIES_MANAGE = 'admin.industries.manage';

    case TALENT_APPLICATIONS_VIEW = 'admin.talent-applications.view';
    case TALENT_APPLICATIONS_ASSIGN_REVIEWER = 'admin.talent-applications.assign-reviewer';
    case TALENT_APPLICATIONS_REVIEW = 'admin.talent-applications.review';
    case TALENT_APPLICATIONS_DECIDE = 'admin.talent-applications.decide';

    case INTERVIEWS_VIEW = 'admin.interviews.view';
    case INTERVIEWS_MANAGE = 'admin.interviews.manage';
    case INTERVIEWS_EVALUATE = 'admin.interviews.evaluate';
    case INTERVIEWS_DECIDE = 'admin.interviews.decide';

    case TALENTS_VIEW = 'admin.talents.view';
    case TALENTS_MANAGE_PROFILE_STATUS = 'admin.talents.manage-profile-status';
    case TALENTS_MANAGE_BLACKLIST = 'admin.talents.manage-blacklist';
    case TALENTS_MANAGE_REAPPLY = 'admin.talents.manage-reapply';
    case TALENTS_DELETE = 'admin.talents.delete';

    case TALENT_REVIEW_FAQS_VIEW = 'admin.talent-review-faqs.view';
    case TALENT_REVIEW_FAQS_MANAGE = 'admin.talent-review-faqs.manage';

    case JOB_FORMS_VIEW = 'admin.job-forms.view';
    case JOB_FORMS_MANAGE = 'admin.job-forms.manage';
    case JOB_FORM_SUBMISSIONS_VIEW = 'admin.job-form-submissions.view';
    case JOB_FORM_SUBMISSIONS_DELETE = 'admin.job-form-submissions.delete';
    case JOB_FORM_SUBMISSIONS_START_HIRING = 'admin.job-form-submissions.start-hiring';

    case HIRING_REQUESTS_VIEW = 'admin.hiring-requests.view';
    case HIRING_REQUESTS_ASSIGN = 'admin.hiring-requests.assign';
    case HIRING_REQUESTS_HANDLE = 'admin.hiring-requests.handle';
    case HIRING_REQUESTS_RESPOND_ON_BEHALF = 'admin.hiring-requests.respond-on-behalf';

    case CONTRACT_TYPES_VIEW = 'admin.contract-types.view';
    case CONTRACT_TYPES_UPDATE = 'admin.contract-types.update';
    case CONTRACT_TYPES_TOGGLE_STATUS = 'admin.contract-types.toggle-status';

    case CLIENTS_VIEW = 'admin.clients.view';
    case CLIENTS_MANAGE = 'admin.clients.manage';
    case CLIENTS_DELETE = 'admin.clients.delete';

    case HELP_REQUESTS_VIEW = 'admin.help-requests.view';
    case HELP_REQUESTS_ASSIGN = 'admin.help-requests.assign';
    case HELP_REQUESTS_HANDLE = 'admin.help-requests.handle';
    case HELP_REQUESTS_DELETE = 'admin.help-requests.delete';

    case PLATFORM_SETTINGS_VIEW = 'admin.platform-settings.view';
    case PLATFORM_SETTINGS_UPDATE = 'admin.platform-settings.update';

    case WEBSITE_FAQS_VIEW = 'admin.website-faqs.view';
    case WEBSITE_FAQS_MANAGE = 'admin.website-faqs.manage';
    case WEBSITE_PARTNERS_VIEW = 'admin.website-partners.view';
    case WEBSITE_PARTNERS_MANAGE = 'admin.website-partners.manage';
    case WEBSITE_TESTIMONIALS_VIEW = 'admin.website-testimonials.view';
    case WEBSITE_TESTIMONIALS_MANAGE = 'admin.website-testimonials.manage';
    case WEBSITE_HIRING_SUPPORT_REQUESTS_VIEW = 'admin.website-hiring-support-requests.view';
    case TALENT_QUIZ_QUESTIONS_MANAGE = 'admin.talent-quiz-questions.manage';

    case TRASH_VIEW = 'admin.trash.view';
    case TRASH_RESTORE = 'admin.trash.restore';
    case TRASH_REMOVE = 'admin.trash.remove';

    public function portal(): PortalTypeEnum
    {
        return PortalTypeEnum::ADMIN;
    }
}
