type Measurement = number | string | null | undefined;

export const cubicCentimetres = (length: Measurement, width: Measurement, height: Measurement): number | undefined => {
  const sides = [length, width, height].map(Number);
  if (!sides.every((side) => Number.isFinite(side) && side > 0)) return undefined;
  const volume = sides.reduce((product, side) => product * side, 1);
  return Number.isFinite(volume) && volume > 0 ? volume : undefined;
};

export const cubicMetres = (length: Measurement, width: Measurement, height: Measurement): number | undefined => {
  const volume = cubicCentimetres(length, width, height);
  return volume === undefined ? undefined : volume / 1_000_000;
};

export const dimensionalKilograms = (length: Measurement, width: Measurement, height: Measurement): number | undefined => {
  const volume = cubicCentimetres(length, width, height);
  return volume === undefined ? undefined : volume / 6_000;
};

const volumeFormatter = new Intl.NumberFormat("vi-VN", { maximumFractionDigits: 6 });

export const formatVolumeNumber = (volume: number) =>
  volume > 0 && volume < 0.0000005 ? "< 0,000001" : volumeFormatter.format(volume);
