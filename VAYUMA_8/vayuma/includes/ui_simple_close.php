<?php
/**
 * Close the simple layout opened by ui_simple.php
 */
?>
<?php if (empty($simpleShellOnly)): ?>
  </div>
</main>
<?php endif; ?>

<?php if (!empty($mobileNav)): ?><script src="frontend/js/mobile-ui.js?v=1" defer></script>
<?php endif; ?>
<script src="frontend/js/vayuma-ui.js" defer></script>
<script src="assets/js/vayuma-language.js" defer></script>
</body>
</html>
