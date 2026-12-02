<?php
/** The privacy page. Plain text; works even before the app is configured. */
header('Content-Type: text/html; charset=utf-8');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
$v = function (string $p): string {
    return htmlspecialchars($p . '?v=' . (is_file(__DIR__ . '/' . $p) ? filemtime(__DIR__ . '/' . $p) : 0), ENT_QUOTES, 'UTF-8');
};
$host = htmlspecialchars((string)($_SERVER['HTTP_HOST'] ?? 'this site'), ENT_QUOTES, 'UTF-8');
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#eef1f4">
<title>Privacy · Thing Collector</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Schibsted+Grotesk:wght@400;500;700;800&amp;display=swap">
<link rel="stylesheet" href="<?= $v('design/tokens.css') ?>">
<link rel="stylesheet" href="<?= $v('assets/css/app.css') ?>">
</head>
<body>
<div class="app">
  <header class="top">
    <a class="wordmark" href="./"><span class="mark" aria-hidden="true"></span>Thing Collector</a>
  </header>
  <main class="prose">
    <h1 class="page-title">Privacy</h1>
    <p class="lede">What Thing Collector at <?= $host ?> keeps about you, who else sees any of it, and how to take it with you or delete it. Last updated 28 November 2026.</p>

    <h2>What’s kept</h2>
    <ul>
      <li><b>Your Google account basics</b>: your email address, name, profile picture link and Google’s account number for you. Nothing else is asked of Google, and the app never sees your Google password.</li>
      <li><b>What you put in</b>: your collections, everything in their inventories (including notes, condition and quantity), your locations, and who you share each collection and location with.</li>
      <li><b>Sign-ins</b>: one cookie keeps you signed in. The server stores only a scrambled (hashed) copy of it, with your browser’s name and when it was last used. Signing out deletes it.</li>
      <li><b>Lookup counts</b>: how many outside lookups and photos you made today, so one person can’t use up the free services everyone shares, and how many of your photos were blocked (below). These counts are thrown away after two days.</li>
    </ul>
    <p>There are no ads, no analytics and no tracking cookies, and nothing is sold or shared for marketing.</p>

    <h2>Who else sees it</h2>
    <ul>
      <li><b>People you share a collection with</b> see that collection and its inventory, and can add to it. They see your email address in its sharing list.</li>
      <li><b>Lookup services</b>: when you scan or type something, the barcode, ISBN or set number is sent to Rebrickable (LEGO), UPCitemdb (other barcodes), Open Library (books) or MusicBrainz (CDs). Who you are isn’t sent. Answers are saved and reused for everyone, so a second scan of the same thing goes nowhere.</li>
      <li><b>Photos</b>: if this site has photo reading turned on and you use “Read label from photo” or “Identify from photos”, the photos are sent to Anthropic’s Claude API to read the label or identify the thing (along with your collection’s name, for “Identify from photos”). Who you are isn’t sent. Anthropic’s own terms cover how long it keeps what it receives.</li>
      <li><b>Photos kept on cards</b>: with “Keep photos on the card” on (it is unless you turn it off), the photos you read are saved with the card, after anything hidden in the files, like your location, is removed. They can be seen by the same people as the card: people in its collection, and people its location is shared with. Remove a photo from the card, or the card itself, and the photo is deleted. Deleting a collection or your account deletes the photos on its cards; photos you added to someone else’s collection stay there with the cards you added. The data download includes them. With the box off, only what was read from the photos is kept.</li>
      <li><b>What can’t be collected here</b>: the same request checks that a photo doesn’t show weapons, nudity or sexual content, drugs, hate symbols, graphic violence, parts of protected animals, a person rather than a thing, or personal documents. A blocked photo isn’t read, kept or charged; your photo history notes that it was blocked, and the site’s log records your account number and the reason. After several in one day, photo reading pauses until the next day.</li>
      <li><b>Your API key and photo credit</b>: if you save your own Anthropic API key in Account, it’s stored encrypted and used only to read the photos you take; Remove key deletes it. Each photo’s cost, and any credit added to your account, is kept so you can see what you’ve spent. Deleting your account deletes both. The data download includes your photo history, never your key.</li>
      <li><b>Pictures, fonts and scripts</b> load in your browser from those services and their image hosts (such as the Cover Art Archive and Open Library covers), Google Fonts, cdnjs and jsDelivr. Like any website, they see your IP address when your browser fetches from them.</li>
      <li><b>Google</b> sees that you signed in here.</li>
      <li><b>The web host</b> (Hostinger) runs the server and keeps its usual access logs and backups.</li>
    </ul>

    <h2>Taking it with you, or deleting it</h2>
    <p>On <a href="./">Your collections</a>, under Your account:</p>
    <ul>
      <li><b>Download all my data</b> gives you a ZIP with a spreadsheet for every collection you can open, your locations and your sharing.</li>
      <li><b>Delete my account</b> removes your account at once, with every collection you own (even shared ones), your locations and your sign-ins. Copies can stay in the host’s routine backups for a while until those are replaced.</li>
    </ul>
    <p>What lookup services said about a product (a set’s name, a book’s author) isn’t about you, so it stays for everyone.</p>

    <h2>Questions</h2>
    <p>Thing Collector is open source. Ask anything, or report a problem, on <a href="https://github.com/redlentil-productions/thingcollector/issues" rel="noopener">its GitHub issues page</a>. Anyone can run their own copy of the app; this page describes the copy at <?= $host ?>, and other copies are run by whoever set them up.</p>
  </main>
</div>
</body>
</html>
