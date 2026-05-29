<?php
/**
 * Shared Navigation Bar
 * Include this at the top of each comparator page.
 * Usage: <?php $activePage = 'definition'; require 'nav.php'; ?>
 */

$currentFile = basename($_SERVER['PHP_SELF']);
$isDefinition = ($currentFile === 'definition_comparator.php' || ($activePage ?? '') === 'definition');
$isData       = ($currentFile === 'data_comparator.php'       || ($activePage ?? '') === 'data');
?>
<nav class="app-nav">
  <div class="nav-inner">
    <a href="#" class="nav-brand">
      <span class="nav-logo">⚡</span>
      <span class="nav-brand-name">Comparator Suite</span>
    </a>
    <div class="nav-links">
      <a href="definition_comparator.php" class="nav-link <?= $isDefinition ? 'active' : '' ?>">
        <span class="nav-icon">🔍</span>
        <span>Definition Comparator</span>
      </a>
      <a href="data_comparator.php" class="nav-link <?= $isData ? 'active' : '' ?>">
        <span class="nav-icon">📊</span>
        <span>Data Comparator</span>
      </a>
    </div>
    <button class="nav-menu-btn" id="nav-menu-btn" aria-label="Toggle menu" onclick="toggleNavMenu()">
      <span></span><span></span><span></span>
    </button>
  </div>
  <div class="nav-mobile-menu" id="nav-mobile-menu">
    <a href="definition_comparator.php" class="nav-mobile-link <?= $isDefinition ? 'active' : '' ?>">🔍 Definition Comparator</a>
    <a href="data_comparator.php"       class="nav-mobile-link <?= $isData       ? 'active' : '' ?>">📊 Data Comparator</a>
  </div>
</nav>

<style>
:root {
  --nav-h: 58px;
}
*, *::before, *::after { box-sizing: border-box; }

.app-nav {
  position: sticky;
  top: 0;
  z-index: 100;
  background: #0f1117;
  border-bottom: 1px solid #2a2f4a;
  backdrop-filter: blur(10px);
  -webkit-backdrop-filter: blur(10px);
}

.nav-inner {
  max-width: 1400px;
  margin: 0 auto;
  height: var(--nav-h);
  display: flex;
  align-items: center;
  padding: 0 1.5rem;
  gap: 1rem;
}

.nav-brand {
  display: flex;
  align-items: center;
  gap: .5rem;
  text-decoration: none;
  flex-shrink: 0;
}
.nav-logo {
  font-size: 1.4rem;
  line-height: 1;
}
.nav-brand-name {
  font-size: .95rem;
  font-weight: 800;
  letter-spacing: -.3px;
  background: linear-gradient(130deg, #5b8cff, #00d4aa);
  -webkit-background-clip: text;
  -webkit-text-fill-color: transparent;
  background-clip: text;
  white-space: nowrap;
}

.nav-links {
  display: flex;
  align-items: center;
  gap: .25rem;
  margin-left: 1.5rem;
}

.nav-link {
  display: flex;
  align-items: center;
  gap: .45rem;
  padding: .45rem 1rem;
  border-radius: 8px;
  text-decoration: none;
  font-size: .88rem;
  font-weight: 500;
  color: #7b86aa;
  transition: background .18s, color .18s;
  white-space: nowrap;
  border: 1px solid transparent;
}
.nav-link:hover {
  background: #1f2438;
  color: #e2e6f8;
}
.nav-link.active {
  background: rgba(91, 140, 255, .12);
  color: #5b8cff;
  border-color: rgba(91, 140, 255, .3);
}
.nav-icon {
  font-size: 1rem;
  line-height: 1;
}

/* Version badge */
.nav-links::after {
  content: 'v7';
  font-size: .65rem;
  font-weight: 700;
  color: #3a4060;
  margin-left: .5rem;
  letter-spacing: .5px;
}

/* Spacer */
.nav-inner::after {
  content: '';
  flex: 1;
}

/* Hamburger */
.nav-menu-btn {
  display: none;
  flex-direction: column;
  justify-content: center;
  gap: 5px;
  width: 36px;
  height: 36px;
  background: none;
  border: 1px solid #2a2f4a;
  border-radius: 7px;
  cursor: pointer;
  padding: 0 8px;
  margin-left: auto;
}
.nav-menu-btn span {
  display: block;
  height: 2px;
  background: #7b86aa;
  border-radius: 2px;
  transition: background .2s;
}
.nav-menu-btn:hover span { background: #e2e6f8; }

/* Mobile menu */
.nav-mobile-menu {
  display: none;
  flex-direction: column;
  border-top: 1px solid #1e2338;
  padding: .5rem 1rem .75rem;
  gap: .25rem;
}
.nav-mobile-menu.open { display: flex; }
.nav-mobile-link {
  text-decoration: none;
  color: #7b86aa;
  font-size: .9rem;
  font-weight: 500;
  padding: .55rem .75rem;
  border-radius: 7px;
  transition: background .18s, color .18s;
}
.nav-mobile-link:hover { background: #1f2438; color: #e2e6f8; }
.nav-mobile-link.active { background: rgba(91,140,255,.12); color: #5b8cff; }

/* Push page body content below sticky nav */
body { padding-top: 0 !important; }
body > *:not(.app-nav):first-of-type { padding-top: 2rem; }

@media (max-width: 600px) {
  .nav-links { display: none; }
  .nav-menu-btn { display: flex; }
  .nav-inner::after { display: none; }
}
</style>

<script>
function toggleNavMenu() {
  document.getElementById('nav-mobile-menu').classList.toggle('open');
}
</script>