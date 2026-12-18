<?php

use GuzzleHttp\Exception\TransferException;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\Drivers\Imagick\Driver as ImagickDriver;
use Intervention\Image\ImageManager;
use rdx\f95\Character;
use rdx\f95\IndexContent;
use rdx\f95\Release;
use rdx\f95\Source;

require 'inc.bootstrap.php';

if ( isset($_POST['priorities']) ) {
	$groups = [];
	foreach ( $_POST['priorities'] as $id => $priority ) {
		$groups[$priority][] = $id;
	}

	foreach ( $groups as $priority => $ids ) {
		Source::updateAll(['priority' => $priority], ['id' => $ids]);
	}

	do_redirect('index');
}

if ( isset($_POST['name'], $_POST['f95_id'], $_POST['developer'], $_POST['patreon'], $_POST['installed'], $_POST['finished'], $_POST['description']) ) {
	$data = [
		'name' => trim($_POST['name']),
		'f95_id' => trim($_POST['f95_id']) ?: null,
		'developer' => trim($_POST['developer']),
		'patreon' => trim($_POST['patreon']) ?: null,
		'installed' => trim($_POST['installed']) ?: null,
		'description' => trim($_POST['description']) ?: null,
		'finished' => trim($_POST['finished']) ?: null,
	];
	if ( isset($_POST['priority']) ) {
		$data['priority'] = $_POST['priority'];
	}

	if ( isset($_POST['id']) ) {
		$id = $_POST['id'];
		$source = Source::find($id);
		$source->update($data);
	}
	else {
		$source = Source::create($data + [
			'created_on' => time(),
			'priority' => max(array_keys(Source::PRIORITIES)),
		]);
		try {
			$source->sync(2);
		}
		catch (TransferException $ex) {}
	}

	setcookie('hilite_source', (string) $source->id);

	do_redirect('index');
}

if ( isset($_POST['edit_release']) ) {
	$release = Release::find($_POST['edit_release']);
	if (!empty($_POST['release_date'])) {
		$release->update([
			'release_date' => trim($_POST['release_date']),
		]);
	}
	elseif (!empty($_POST['version'])) {
		$release->update([
			'version' => trim($_POST['version']),
		]);
	}
	else {
		http_response_code(400);
		exit('Do what?');
	}
	http_response_code(204);
	exit;
}

if ( isset($_POST['delete_release']) ) {
	Release::find($_POST['delete_release'])->delete();
	http_response_code(204);
	exit;
}

if ( isset($_POST['delete_source']) ) {
	Source::find($_POST['delete_source'])->delete();
	http_response_code(204);
	exit;
}

if ( isset($_GET['edit'], $_POST['char_name'], $_POST['char_role'], $_FILES['char_file'], $_POST['char_cutout']) ) {
	$source = Source::find($_GET['edit']);
// print_r($_POST);
// print_r($source->characters);
// exit;

	$id = null;
	$hash = 'characters-form-add';
	if (strlen(trim($_POST['char_name']))) {
		Character::insert([
			'source_id' => $source->id,
			'name' => $_POST['char_name'],
			'role' => $_POST['char_role'],
		]);
		$id = db()->insert_id();
		$hash = 'characters-id-' . $id;
	}

	if ($id && $_FILES['char_file']['tmp_name'] && !$_FILES['char_file']['error']) {
		[$x, $y, $s] = explode(',', $_POST['char_cutout'] . ',,');
		if (is_numeric($x) && is_numeric($y) && is_numeric($s)) {
			$imageManager = ImageManager::usingDriver(class_exists(\Imagick::class) ? ImagickDriver::class : GdDriver::class);
			$img = $imageManager->decodePath($_FILES['char_file']['tmp_name']);
			$img->crop(max(0, $s), max(0, $s), max(0, $x), max(0, $y));
			$img->resize(200, 200);
			// echo $img->response('jpg', 70);
			$img->save($filepath = __DIR__ . '/' . CHARS_DIR . '/' . $id . '.jpg');
			@chmod($filepath, 0666);
		}
	}

	foreach ($_POST['char'] ?? [] as $id => $char) {
		if (strlen(trim($char['name'])) && isset($source->characters[$id])) {
			$source->characters[$id]->update($char);
		}
	}

	$delete = (array) ($_POST['char_delete'] ?? []);
	foreach ($source->characters as $char) {
		if (in_array($char->id, $delete)) {
			$char->deleteImage();
			$char->delete();
		}
	}

	do_redirect("index#$hash", ['edit' => $source->id]);
}

if ( isset($_GET['sync']) ) {
	$source = Source::find($_GET['sync']);
	$source->sync();

	setcookie('hilite_source', (string) $source->id);

	do_redirect('index');
}

$hilite = $_COOKIE['hilite_source'] ?? 0;
if ($hilite) setcookie('hilite_source', '', 1);

$index = IndexContent::fromSearch(trim($_GET['search'] ?? ''));
$index->hiliteSource = $hilite;
$index->eagerLoad();
$index->setTotals(
	Source::count('1=1'),
	Release::count('source_id in (select source_id from releases group by source_id having count(1) > 1)'),
);

if ( ($_SERVER['HTTP_ACCEPT'] ?? '') == 'html/partial' ) {
	header('Cache-Control: no-store, no-cache, must-revalidate');
	include 'tpl.tables.php';
	echo "<!--\n" . trim(print_r(db()->queries, true)) . "\n-->\n";
	exit;
}

include 'tpl.header.php';

$patreons = array_values(Source::fields('patreon', 'patreon IS NOT NULL ORDER BY patreon'));

$releaseStats = db()->fetch("
	select priority, num_releases, count(1) num
	from (
		select s.id source_id, s.priority, count(r.id) num_releases
		from sources s
		left join releases r on r.source_id = s.id
		group by s.id, s.priority
	) x
	group by priority, num_releases
");
// print_r($releaseStats);
$releaseStatsGroups = array_reduce($releaseStats, function(array $grid, stdClass $source) {
	$grid[$source->priority][$source->num_releases] = $source->num;
	return $grid;
}, []);
// print_r($releaseStatsGroups);

$sourceRatings = db()->fetch("
	select priority, round((cast(f95_rating as float)) / 10) rating, count(1) num_sources
	from sources
	where f95_rating is not null
	group by priority, rating
	order by rating desc, priority desc
");
// print_r($sourceRatings);
$sourceRatingsGroups = array_reduce($sourceRatings, function(array $grid, stdClass $source) {
	$grid[$source->priority][(int) $source->rating] = $source->num_sources;
	return $grid;
}, []);
// print_r($sourceRatingsGroups);

$edit = Source::find($_GET['edit'] ?? 0);

?>
<img id="source-banner" />

<p>
	<input <?= $edit ? '' : 'autofocus' ?> type="search" placeholder="Name &amp; developer..." value="<?= html($_GET['search'] ?? '') ?>" />
	<button onclick="return window.open('https://google.com/search?q=site:<?= F95_HOST ?>+' + encodeURIComponent(this.previousElementSibling.value)), false">&#128269;</button>
</p>

<div id="tables">
	<? include 'tpl.tables.php' ?>
</div>

<br>

<form method="post" action>
	<fieldset>
		<? if ($edit): ?>
			<legend class="hilited">Edit source</legend>
			<input type="hidden" name="id" value="<?= $edit->id ?>" />
			<p>
				Created: <?= date('Y-m-d H:i', $edit->created_on) ?>
				<a class="goto" target="_blank" href="<?= html($edit->last_release->url) ?>">&#10132;</a>
				<a class="search-icon" href data-query="<?= html($edit->name) ?>">&#128270;</a>
			</p>
		<? else: ?>
			<legend>Add source</legend>
		<? endif ?>
		<p>Name: <input name="name" required value="<?= html($edit->name ?? '') ?>" <?= $edit ? 'autofocus' : '' ?> /></p>
		<p>F95 ID: <input name="f95_id" pattern="^\d+$" value="<?= html($edit->f95_id ?? '') ?>" /></p>
		<? if ($edit): ?>
			<p>Priority: <select name="priority"><? foreach (Source::PRIORITIES as $prio => $foo): ?><option value="<?= $prio ?>" <?= $edit->priority == $prio ? 'selected' : '' ?>><?= $prio ?> &nbsp;</option><? endforeach ?></select></p>
		<? endif ?>
		<p>Developer: <input name="developer" value="<?= html($edit->developer ?? '') ?>" /></p>
		<p>Patreon: <input name="patreon" value="<?= html($edit->patreon ?? '') ?>" list="dl-patreons" /></p>
		<p>Installed version: <input name="installed" value="<?= html($edit->installed ?? '') ?>" autocomplete="off" list="dl-versions" /></p>
		<p>Finished: <input name="finished" type="date" value="<?= html($edit->finished ?? '') ?>" /></p>
		<p><textarea name="description" cols="35" rows="3" placeholder="Description..."><?= html($edit->description ?? '') ?></textarea></p>
		<p><button>Save</button></p>
	</fieldset>

	<datalist id="dl-patreons">
		<? foreach ($patreons as $patreon): ?>
			<option value="<?= html($patreon) ?>">
		<? endforeach ?>
	</datalist>

	<? if ($edit): ?>
		<datalist id="dl-versions">
			<? foreach ($edit->versions as $version): ?>
				<option value="<?= html($version) ?>">
			<? endforeach ?>
		</datalist>
	<? endif ?>
</form>

<? if ($edit): ?>
	<br>

	<form method="post" action enctype="multipart/form-data">
		<fieldset>
			<legend>Characters (<?= count($edit->characters) ?>)</legend>

			<div class="characters-wrapper">
				<table class="characters">
					<thead>
						<tr>
							<th></th>
							<th>Name</th>
							<th>Role</th>
							<th>Delete?</th>
						</tr>
					</thead>
					<tbody>
						<? foreach ($edit->characters as $char): ?>
							<tr
								id="characters-id-<?= $char->id ?>"
								class="<?= $char->public_path ? '' : 'no-picture' ?> <?= substr($char->name, 0, 1) == '?' ? 'no-name' : '' ?>"
							>
								<td>
									<? if ($char->public_path): ?>
										<img src="<?= html($char->public_path) ?>" class="char" />
									<? endif ?>
								</td>
								<td><input class="text" name="char[<?= $char->id ?>][name]" value="<?= html($char->name) ?>" /></td>
								<td><input class="text" name="char[<?= $char->id ?>][role]" value="<?= html($char->role) ?>" /></td>
								<td>
									<input type="checkbox" name="char_delete[]" value="<?= $char->id ?>" />
									<button type="button" class="reupload-character" data-name="<?= html($char->name) ?>" data-role="<?= html($char->role) ?>" style="float: right">⇩</button>
								</td>
							</tr>
						<? endforeach ?>
					</tbody>
				</table>
				<? if (count($edit->characters) > 10): ?>
					<div class="characters-scroll">
						<a href data-block="start" hidden>&#11014;&#65039;</a>
						<a href data-block="end" hidden>&#11015;&#65039;</a>
					</div>
				<? endif ?>
			</div>

			<br>

			<fieldset>
				<a id="characters-form-add" style="position: relative; top: -200px"></a>
				<legend>Add</legend>

				<p>Name: <input name="char_name" /></p>
				<p>Role: <input name="char_role" list="dl-char-roles" /></p>
				<p>
					<input name="char_file" type="file" />
					<input name="char_cutout" tabindex="-1" placeholder="cutout coords..." style="opacity: 0.5" />
				</p>
				<p><button>Save</button></p>
				<div id="char_image"></div>
			</fieldset>

			<datalist id="dl-char-roles">
				<? $roles = array_filter(array_unique(array_column($edit->characters, 'role'))) ?>
				<? $roles = [...$roles, ...array_map(fn($char) => "$char->name's ", $edit->characters)] ?>
				<? natcasesort($roles) ?>
				<? foreach ($roles as $role): ?>
					<option value="<?= html($role) ?>">
				<? endforeach ?>
			</datalist>
		</fieldset>
	</form>
<? endif ?>

<br>

<div id="stats" style="display: flex; overflow-x: auto">
	<?php include 'tpl.stats.php' ?>
</div>

<script>
window.URL_PATTERN = /^<?= strtr(preg_quote(F95_URL, '/'), [
	preg_quote('{name}') => '[^\/\.]+',
	preg_quote('{id}') => '(\d+)',
]) ?>/;
window.PRIORITIES = <?= json_encode(array_keys(Source::PRIORITIES)) ?>;
</script>
<script defer async src="<?= html_asset('script.js') ?>"></script>
<link rel="stylesheet" href="<?= html_asset('croppr.css') ?>">
<script defer async src="<?= html_asset('croppr.js') ?>"></script>
<?php

include 'tpl.footer.php';
