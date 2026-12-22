<?php
// Read-only list of approvals used by Migration.

use local_coursemigrator_origin\access;
use local_coursemigrator_origin\approvals;

require_once(__DIR__ . '/../../config.php');

require_login();
$PAGE->set_context(context_system::instance());
$PAGE->set_url(new moodle_url('/local/coursemigrator_origin/approved.php'));
access::require_management();

$component = 'local_coursemigrator_origin';
$title = get_string('approvedcategoriesandcourses', $component);
$PAGE->set_pagelayout('embedded');
$PAGE->set_title($title);
$PAGE->set_heading($title);

$approved = approvals::listing();
echo $OUTPUT->header();
?>

<style>
@media print {
    #approval-print-actions {
        display: none !important;
    }
    #approval-listing thead {
        display: table-header-group;
    }
    #approval-listing tr, #approval-listing li {
        break-inside: avoid;
    }
    #approval-listing h2 {
        break-after: avoid;
    }
    #approval-listing .table-responsive {
        overflow: visible;
    }
}
</style>

<main class="container py-3" id="approval-listing">
    <div class="d-flex flex-wrap mb-3" id="approval-print-actions" style="gap: 0.5rem;">
        <a class="btn btn-secondary" href="<?= new moodle_url('/local/coursemigrator_origin/migration.php') ?>">
            <?= get_string('backtomigration', $component) ?>
        </a>
        <button class="btn btn-primary" type="button" id="print-approvals">
            <?= get_string('printapprovalspdf', $component) ?>
        </button>
    </div>

    <h1><?= s($title) ?></h1>
    <p><?= get_string('approvalcoverage', $component) ?></p>

    <section class="mb-4" aria-labelledby="approved-category-heading">
        <h2 class="h4" id="approved-category-heading"><?= get_string('approvedcategories', $component) ?></h2>
        <?php if ($approved['categories']): ?>
            <ul>
                <?php foreach ($approved['categories'] as $category): ?>
                    <li><?= s($category['path']) ?></li>
                <?php endforeach; ?>
            </ul>
        <?php else: ?>
            <p><?= get_string('noapprovedcategories', $component) ?></p>
        <?php endif; ?>
    </section>

    <section aria-labelledby="approved-course-heading">
        <h2 class="h4" id="approved-course-heading"><?= get_string('approvedindividualcourses', $component) ?></h2>
        <?php if ($approved['courses']): ?>
            <div class="table-responsive">
                <table class="table table-sm">
                    <thead>
                        <tr>
                            <th scope="col"><?= get_string('course') ?></th>
                            <th scope="col"><?= get_string('shortname') ?></th>
                            <th scope="col"><?= get_string('category') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($approved['courses'] as $course): ?>
                            <tr>
                                <td><?= s($course['name']) ?></td>
                                <td><?= s($course['shortname']) ?></td>
                                <td><?= s($course['path']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <p><?= get_string('noapprovedcourses', $component) ?></p>
        <?php endif; ?>
    </section>
</main>

<script>
document.getElementById('print-approvals').addEventListener('click', function () {
    window.print();
});
</script>

<?php echo $OUTPUT->footer(); ?>
