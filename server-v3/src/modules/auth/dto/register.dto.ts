import { IsNotEmpty, Matches, ValidateIf } from 'class-validator';

const EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

/** POST /register 入参校验：邮箱非必填，空串视同未填（与原有逻辑一致） */
export class RegisterDto {
  @IsNotEmpty({ message: '用户名和密码不能为空' })
  username!: string;

  @IsNotEmpty({ message: '用户名和密码不能为空' })
  password!: string;

  @ValidateIf((o: RegisterDto) => o.email !== undefined && o.email !== null && o.email !== '')
  @Matches(EMAIL_RE, { message: '邮箱格式不正确' })
  email?: string;

  [key: string]: unknown;
}
