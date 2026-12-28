import { BadRequestException, ValidationError, ValidationPipe } from '@nestjs/common';

/** 递归收集校验失败提示并去重（保持单条字符串 message，与现有 {code,message} 信封一致） */
function collectMessages(errors: ValidationError[]): string[] {
  const out: string[] = [];
  for (const err of errors) {
    if (err.constraints) out.push(...Object.values(err.constraints).map(String));
    if (err.children && err.children.length) out.push(...collectMessages(err.children));
  }
  return Array.from(new Set(out));
}

/**
 * 全局参数校验（class-validator）。
 * 只对声明为 DTO 类的参数生效：@Body()/@Query() 仍是 Record<string, unknown> 或原生类型
 * （String/Number/Object 等）的接口会被 Nest 的 ValidationPipe 自动跳过，行为不变。
 * whitelist / transform 均关闭：不裁剪未知字段、不改写入参类型，避免影响现有接口。
 * 校验失败抛 BadRequestException，经 AllExceptionsFilter 输出 {code:400,message:'...'}。
 */
export function createValidationPipe(): ValidationPipe {
  return new ValidationPipe({
    whitelist: false,
    forbidNonWhitelisted: false,
    transform: false,
    exceptionFactory: (errors: ValidationError[]) => {
      const msgs = collectMessages(errors);
      return new BadRequestException(msgs.length ? msgs.join('; ') : '参数校验失败');
    },
  });
}
