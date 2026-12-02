const tailShapes = [
  [],
  ['is-feature'],
  ['is-wide', 'is-wide'],
  ['is-wide', '', ''],
  ['', '', '', ''],
  ['is-feature', '', '', '', ''],
  ['is-tall', '', '', 'is-tall', '', ''],
  ['is-tall', '', '', '', '', '', ''],
  ['', '', '', '', '', '', '', ''],
];
const featureOnRight = ['', '', 'is-feature', '', ''];

export function galleryPreviewSizes(shape) {
  const wide = shape === 'is-feature' || shape === 'is-wide';
  return wide
    ? '(max-width: 1120px) 100vw, 50vw'
    : '(max-width: 720px) 100vw, (max-width: 1120px) 50vw, 25vw';
}

export function planGalleryShapes(length) {
  const shapes = [];
  let remaining = length;
  let moveFeatureRight = false;
  let moveTallLeft = false;
  let nextBand = 5;

  while (remaining > 8) {
    // With only nine items left, a group of five preserves a complete last row.
    if (nextBand === 5 || remaining === 9) {
      shapes.push(...(moveFeatureRight ? featureOnRight : tailShapes[5]));
      moveFeatureRight = !moveFeatureRight;
      nextBand = 6;
      remaining -= 5;
    } else {
      shapes.push(...(moveTallLeft ? tailShapes[6] : ['', 'is-tall', 'is-tall', '', '', '']));
      moveTallLeft = !moveTallLeft;
      nextBand = 5;
      remaining -= 6;
    }
  }

  const tail = remaining === 5 && moveFeatureRight ? featureOnRight : tailShapes[remaining];
  return shapes.concat(tail);
}
