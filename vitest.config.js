import { defineConfig } from 'vitest/config';

export default defineConfig({
  test: {
    include: ['test/*.test.js'],
    hookTimeout: 45000,
    testTimeout: 60000,
  },
});
