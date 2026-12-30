export async function readableRecoveryAction(link) {
  const colors = await link.evaluate(async (node) => {
    // The primary link transitions from the browser's default anchor color.
    await document.fonts.ready;
    await Promise.all(node.getAnimations().map((animation) => animation.finished));
    const style = getComputedStyle(node);
    const luminance = (color) => {
      const [r, g, b] = color.match(/\d+/g).map(Number).map((value) => {
        const c = value / 255;
        return c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
      });
      return 0.2126 * r + 0.7152 * g + 0.0722 * b;
    };
    return {
      primary: node.matches(".btn-solid.theme-primary"),
      color: style.color,
      background: style.backgroundColor,
      contrast: (luminance(style.color) + 0.05) / (luminance(style.backgroundColor) + 0.05),
      height: node.getBoundingClientRect().height,
    };
  });
  console.log("Recovery action", JSON.stringify(colors));
  return (
    colors.primary &&
      colors.color === "rgb(255, 255, 255)" &&
      colors.background === "rgb(40, 84, 183)" &&
      colors.contrast >= 4.5 &&
      colors.height >= 44
  );
}
